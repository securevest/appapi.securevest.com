<?php

namespace App\Services;

use App\Exceptions\VfdNotSentException;
use App\Models\CurrencyConversion;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Models\VfdTransfer;
use App\Services\Vfd\VfdClient;
use App\Services\Vfd\VfdMoveService;
use App\Support\WalletLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Naira <-> dollar conversion.
 *
 * The Naira side is real money at VFD; the dollar side is the customer's
 * dollar balance on SecureVest's books.
 *
 *   Naira -> dollars (buy rate):
 *     1. WalletLock; VFD pre-check: the customer's VFD account holds the Naira.
 *     2. Reserve: Naira wallet debited (ledger), conversion 'reserved'.
 *     3. VFD: customer's account -> corporate account.
 *     4. Successful: dollars credited. Failed / not sent: Naira returned.
 *
 *   Dollars -> Naira (sell rate):
 *     1. WalletLock; VFD pre-check: the corporate account holds the Naira.
 *     2. Reserve: dollar wallet debited (ledger), conversion 'reserved'.
 *     3. VFD: corporate account -> customer's account.
 *     4. Successful: Naira credited. Failed / not sent: dollars returned.
 *
 * Pending at VFD: the conversion stays 'reserved' and is finished by the
 * SettleCurrencyConversion listener or the fx:settle-conversions job.
 * Debits are recorded as successful when reserved and reversed with a credit,
 * so the ledger always matches the wallet.
 *
 * Amounts: Naira -> dollars gives whole cents (rounded down) and charges
 * exactly what those cents cost (rounded up). Dollars -> Naira pays the Naira
 * rounded down. SecureVest never over-pays on rounding.
 *
 * Profit (saved when the conversion completes), against the cost rate finance
 * set when the conversion started:
 *   Naira -> dollars   Naira paid  - dollars x cost rate
 *   Dollars -> Naira   dollars x cost rate - Naira paid out
 * No cost rate set: profit is left empty.
 */
class CurrencyConversionService
{
    public const PURPOSE = 'currency_conversion';

    private ?int $categoryId = null;
    private bool $categoryLoaded = false;

    public function __construct(
        private FxSettings $fx,
        private VfdMoveService $moves,
        private VfdClient $vfd,
        private TierLimitService $limits,
        private TransactionHashService $hashes,
    ) {}

    /** Today's rates, and whether conversion is available right now. */
    public function rates(): array
    {
        $s = $this->fx->all();
        $buy = (float) $s['usd_buy_rate'];
        $sell = (float) $s['usd_sell_rate'];
        $updatedAt = $this->fx->ratesUpdatedAt();
        $maxAgeHours = $this->fx->maxRateAgeHours(); // capped at 24 hours

        $reason = match (true) {
            !config('fx.enabled') => 'Dollar conversion is not available yet.',
            $buy <= 0 || $sell <= 0 || $sell > $buy => 'Dollar conversion is paused while rates are updated.',
            $updatedAt < now()->subHours($maxAgeHours)->getTimestamp() => 'Dollar conversion is paused while rates are updated.',
            default => null,
        };

        if ($reason !== null && config('fx.enabled') && $sell > $buy) {
            Log::critical('FX: sell rate is higher than buy rate; conversions refused', ['buy' => $buy, 'sell' => $sell]);
        }

        return [
            'available' => $reason === null,
            'reason' => $reason,
            'buy_rate' => $buy,
            'sell_rate' => $sell,
            'min_usd' => (float) $s['min_conversion_usd'],
            'max_usd_balance' => (float) $s['max_usd_balance'],
            'rates_updated_at' => $updatedAt ? date(DATE_ATOM, $updatedAt) : null,
        ];
    }

    /**
     * What a conversion would give. $amount is in the currency being converted
     * FROM: Naira for ngn_to_usd, dollars for usd_to_ngn.
     *
     * @throws ValidationException
     */
    public function quote(string $direction, string|float $amount): array
    {
        $rates = $this->rates();

        if (!$rates['available']) {
            throw ValidationException::withMessages(['amount' => [$rates['reason']]]);
        }

        $amount = $this->money($amount);

        if ($direction === CurrencyConversion::NGN_TO_USD) {
            $rate = $this->money($rates['buy_rate']);
            $usd = bcdiv($amount, $rate, 2);
            $ngn = $this->ceil2(bcmul($usd, $rate, 6));
        } elseif ($direction === CurrencyConversion::USD_TO_NGN) {
            $rate = $this->money($rates['sell_rate']);
            $usd = $amount;
            $ngn = bcmul($usd, $rate, 2);
        } else {
            throw ValidationException::withMessages(['direction' => ['Choose a conversion direction.']]);
        }

        $minUsd = $this->money($rates['min_usd']);

        if (bccomp($usd, $minUsd, 2) < 0) {
            throw ValidationException::withMessages(['amount' => [
                'The minimum conversion is $' . number_format((float) $minUsd, 2)
                . ($direction === CurrencyConversion::NGN_TO_USD ? ' (₦' . number_format((float) $this->ceil2(bcmul($minUsd, $rate, 6)), 2) . ').' : '.'),
            ]]);
        }

        $maxMove = $this->money(config('vfd.max_move', 1000000));

        if (bccomp($ngn, $maxMove, 2) === 1) {
            throw ValidationException::withMessages(['amount' => ['The most you can convert at once is ₦' . number_format((float) $maxMove, 2) . '.']]);
        }

        return [
            'direction' => $direction,
            'ngn_amount' => (float) $ngn,
            'usd_amount' => (float) $usd,
            'rate' => (float) $rate,
        ];
    }

    /**
     * @throws ValidationException
     * @throws \App\Exceptions\WalletBusyException
     */
    public function convert(User $user, string $direction, string|float $amount, ?Request $request = null): CurrencyConversion
    {
        $q = $this->quote($direction, $amount);
        $ngn = $this->money($q['ngn_amount']);
        $usd = $this->money($q['usd_amount']);
        $rate = $this->money($q['rate']);
        $toUsd = $direction === CurrencyConversion::NGN_TO_USD;

        $narration = $toUsd
            ? 'Converted ₦' . number_format((float) $ngn, 2) . ' to $' . number_format((float) $usd, 2) . ' at ₦' . number_format((float) $rate, 2) . '/$1'
            : 'Converted $' . number_format((float) $usd, 2) . ' to ₦' . number_format((float) $ngn, 2) . ' at ₦' . number_format((float) $rate, 2) . '/$1';

        return WalletLock::run($user->id, function () use ($user, $direction, $toUsd, $ngn, $usd, $rate, $narration, $request) {
            if (config('vfd.enabled')) {
                $toUsd ? $this->precheckCustomer($user, $ngn) : $this->precheckCorporate($ngn);
            }

            $conversion = DB::transaction(function () use ($user, $direction, $toUsd, $ngn, $usd, $rate, $narration, $request) {
                $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $reference = 'FX-' . Str::upper(Str::random(16));

                if ($toUsd) {
                    $this->limits->assertWithinLimit($locked, (float) $ngn);

                    if (bccomp($this->money($locked->ngn_balance), $ngn, 2) < 0) {
                        throw ValidationException::withMessages(['amount' => ['Insufficient Naira balance.']]);
                    }

                    $max = $this->money($this->fx->get('max_usd_balance'));

                    if (bccomp(bcadd($this->money($locked->usd_balance), $usd, 2), $max, 2) === 1) {
                        $room = bcsub($max, $this->money($locked->usd_balance), 2);

                        throw ValidationException::withMessages(['amount' => [
                            bccomp($room, '0', 2) <= 0
                                ? 'You already hold the maximum dollar balance of $' . number_format((float) $max, 2) . '.'
                                : 'You can add up to $' . number_format((float) $room, 2) . ' more. The maximum dollar balance is $' . number_format((float) $max, 2) . '.',
                        ]]);
                    }

                    $debit = $this->post($locked, 'debit', 'NGN', $ngn, $reference . '-D', $narration, 'vfd', $request);
                } else {
                    if (bccomp($this->money($locked->usd_balance), $usd, 2) < 0) {
                        throw ValidationException::withMessages(['amount' => ['Insufficient dollar balance.']]);
                    }

                    // The maximum covers the wallet AND savings.
                    $maxNgn = $this->limits->maxBalanceFor($locked);

                    if ($maxNgn !== null) {
                        $this->limits->assertCanHold($locked, (float) $ngn,
                            'This would take you over your limit. ' . $this->limits->holdLimitMessage($locked));
                    }

                    $debit = $this->post($locked, 'debit', 'USD', $usd, $reference . '-D', $narration, 'securevest', $request);
                }

                return CurrencyConversion::create([
                    'user_id' => $locked->id,
                    'reference' => $reference,
                    'direction' => $direction,
                    'ngn_amount' => $ngn,
                    'usd_amount' => $usd,
                    'rate' => $rate,
                    'cost_rate' => $this->costRate(),
                    'status' => CurrencyConversion::RESERVED,
                    'vfd_reference' => $reference . '-V',
                    'debit_transaction_id' => $debit->id,
                ]);
            });

            if (!config('vfd.enabled')) {
                $this->complete($conversion);

                return $conversion->fresh();
            }

            try {
                $transfer = $toUsd
                    ? $this->moves->debitToPool($user->fresh(), $ngn, $conversion->vfd_reference, self::PURPOSE, $narration)
                    : $this->moves->creditFromPool($user->fresh(), $ngn, $conversion->vfd_reference, self::PURPOSE, $narration);
            } catch (VfdNotSentException|\InvalidArgumentException $e) {
                $this->reverse($conversion, 'Not sent to the bank: ' . $e->getMessage());

                return $conversion->fresh();
            }

            $this->settle($conversion, $transfer);

            return $conversion->fresh();
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Settlement (request, listener, or the fx:settle-conversions job)
    // ═════════════════════════════════════════════════════════════════════

    public function settle(CurrencyConversion $conversion, VfdTransfer $transfer): void
    {
        if ($transfer->isSuccessful()) {
            $this->complete($conversion);
        } elseif ($transfer->isFailed()) {
            $this->reverse($conversion, $transfer->failure_reason ?: 'The bank did not complete the conversion.');
        }
        // Pending: left for the listener / job.
    }

    /** For the job: finish a conversion still 'reserved' a few minutes after it started. */
    public function settleReserved(CurrencyConversion $conversion): void
    {
        if ($conversion->status !== CurrencyConversion::RESERVED || !$conversion->vfd_reference) {
            return;
        }

        $transfer = VfdTransfer::where('reference', $conversion->vfd_reference)->first();

        if (!$transfer) {
            // Every move is recorded before it is sent, so no record means it was never sent.
            if ($conversion->created_at->lt(now()->subMinutes(10))) {
                $this->reverse($conversion, 'Never sent to the bank.');
            }

            return;
        }

        if ($transfer->isPending()) {
            $transfer = $this->moves->recheck($transfer);
        }

        $this->settle($conversion, $transfer);
    }

    /** The Naira moved at VFD: credit the other currency. */
    public function complete(CurrencyConversion $conversion): void
    {
        DB::transaction(function () use ($conversion) {
            $locked = User::whereKey($conversion->user_id)->lockForUpdate()->firstOrFail();
            $c = CurrencyConversion::whereKey($conversion->id)->lockForUpdate()->firstOrFail();

            if ($c->status !== CurrencyConversion::RESERVED) {
                return;
            }

            $toUsd = $c->direction === CurrencyConversion::NGN_TO_USD;
            $narration = $toUsd
                ? 'Received $' . number_format((float) $c->usd_amount, 2) . ' for ₦' . number_format((float) $c->ngn_amount, 2)
                : 'Received ₦' . number_format((float) $c->ngn_amount, 2) . ' for $' . number_format((float) $c->usd_amount, 2);

            $credit = $toUsd
                ? $this->post($locked, 'credit', 'USD', $this->money($c->usd_amount), $c->reference . '-C', $narration, 'securevest')
                : $this->post($locked, 'credit', 'NGN', $this->money($c->ngn_amount), $c->reference . '-C', $narration, 'vfd');

            $c->forceFill([
                'status' => CurrencyConversion::COMPLETED,
                'profit' => self::profitFor($c),
                'credit_transaction_id' => $credit->id,
                'completed_at' => now(),
            ])->save();

            ActivityLogger::log(
                userId: $locked->id,
                action: 'currency_converted',
                description: $toUsd
                    ? "Converted ₦{$c->ngn_amount} to \${$c->usd_amount} at ₦{$c->rate}/\$1"
                    : "Converted \${$c->usd_amount} to ₦{$c->ngn_amount} at ₦{$c->rate}/\$1",
                metadata: ['currency_conversion_id' => $c->id, 'reference' => $c->reference],
            );
        });
    }

    /** VFD refused, or it was never sent: give back what was taken. */
    public function reverse(CurrencyConversion $conversion, string $reason): void
    {
        DB::transaction(function () use ($conversion, $reason) {
            $locked = User::whereKey($conversion->user_id)->lockForUpdate()->firstOrFail();
            $c = CurrencyConversion::whereKey($conversion->id)->lockForUpdate()->firstOrFail();

            if ($c->status !== CurrencyConversion::RESERVED) {
                return;
            }

            $toUsd = $c->direction === CurrencyConversion::NGN_TO_USD;
            $narration = 'Conversion reversed: ' . ($toUsd ? '₦' . number_format((float) $c->ngn_amount, 2) : '$' . number_format((float) $c->usd_amount, 2)) . ' returned';

            $refund = $toUsd
                ? $this->post($locked, 'credit', 'NGN', $this->money($c->ngn_amount), $c->reference . '-R', $narration, 'vfd')
                : $this->post($locked, 'credit', 'USD', $this->money($c->usd_amount), $c->reference . '-R', $narration, 'securevest');

            $c->forceFill([
                'status' => CurrencyConversion::REVERSED,
                'reversal_transaction_id' => $refund->id,
                'failure_reason' => mb_substr($reason, 0, 1000),
                'completed_at' => now(),
            ])->save();

            ActivityLogger::log(
                userId: $locked->id,
                action: 'currency_conversion_reversed',
                description: "Conversion {$c->reference} reversed: {$reason}",
                metadata: ['currency_conversion_id' => $c->id],
            );
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════

    private function precheckCustomer(User $user, string $ngn): void
    {
        if (empty($user->vfd_account_number)) {
            throw ValidationException::withMessages(['amount' => ['Your account is not ready yet. Please complete identity verification first.']]);
        }

        $enquiry = $this->vfd->accountEnquiry((string) $user->vfd_account_number);

        if (!($enquiry['success'] ?? false)) {
            throw ValidationException::withMessages(['amount' => ["We couldn't reach the bank to confirm your balance. Please try again in a moment."]]);
        }

        if (bccomp($this->money($enquiry['account_balance']), $ngn, 2) < 0) {
            Log::warning('FX pre-check: customer VFD balance below conversion amount', [
                'user_id' => $user->id,
                'needed' => $ngn,
                'vfd_balance' => $enquiry['account_balance'],
                'wallet_balance' => $user->ngn_balance,
            ]);

            throw ValidationException::withMessages(['amount' => ['Insufficient Naira balance.']]);
        }
    }

    private function precheckCorporate(string $ngn): void
    {
        $account = (string) config('vfd.corporate_account');
        $enquiry = $account !== '' ? $this->vfd->accountEnquiry($account) : ['success' => false];

        if (!($enquiry['success'] ?? false) || bccomp($this->money($enquiry['account_balance'] ?? 0), $ngn, 2) < 0) {
            Log::critical('FX pre-check: corporate account cannot cover a dollar-to-Naira conversion', [
                'needed' => $ngn,
                'balance' => $enquiry['account_balance'] ?? null,
            ]);

            throw ValidationException::withMessages(['amount' => ['Dollar to Naira conversion is temporarily unavailable. Please try again later.']]);
        }
    }

    /** Moves one currency on the locked user and records it, hash-chained. */
    private function post(User $locked, string $type, string $currency, string $amount, string $reference, string $narration, string $provider, ?Request $request = null): Transaction
    {
        $ngnBefore = $this->money($locked->ngn_balance);
        $usdBefore = $this->money($locked->usd_balance);
        $apply = fn (string $balance) => $type === 'credit' ? bcadd($balance, $amount, 2) : bcsub($balance, $amount, 2);

        $ngnAfter = $currency === 'NGN' ? $apply($ngnBefore) : $ngnBefore;
        $usdAfter = $currency === 'USD' ? $apply($usdBefore) : $usdBefore;

        $locked->forceFill(['ngn_balance' => $ngnAfter, 'usd_balance' => $usdAfter])->save();

        $txn = Transaction::create([
            'reference' => $reference,
            'user_id' => $locked->id,
            'transaction_category_id' => $this->categoryId(),
            'type' => $type,
            'channel' => 'app',
            'currency' => $currency,
            'amount' => $amount,
            'fee' => 0,
            'total_amount' => $amount,
            'ngn_balance_before' => $ngnBefore,
            'ngn_balance_after' => $ngnAfter,
            'usd_balance_before' => $usdBefore,
            'usd_balance_after' => $usdAfter,
            'status' => 'successful',
            'initiated_at' => now(),
            'completed_at' => now(),
            'provider' => $provider,
            'provider_reference' => preg_replace('/-[DCR]$/', '', $reference),
            'narration' => mb_substr($narration, 0, 255),
            'ip_address' => $request?->ip(),
        ]);

        $this->hashes->chainAndSave($txn);

        return $txn;
    }

    /** What SecureVest earns on a conversion, from its saved cost rate. Null when none was set. */
    public static function profitFor(CurrencyConversion $c): ?string
    {
        if ($c->cost_rate === null || bccomp((string) $c->cost_rate, '0', 2) <= 0) {
            return null;
        }

        $cost = bcmul((string) $c->usd_amount, (string) $c->cost_rate, 2);

        return $c->direction === CurrencyConversion::NGN_TO_USD
            ? bcsub((string) $c->ngn_amount, $cost, 2)
            : bcsub($cost, (string) $c->ngn_amount, 2);
    }

    private function costRate(): ?string
    {
        $cost = $this->fx->get('usd_cost_rate');

        return $cost > 0 ? $this->money($cost) : null;
    }

    private function categoryId(): ?int
    {
        if (!$this->categoryLoaded) {
            $this->categoryId = TransactionCategory::where('slug', 'conversion')->value('id');
            $this->categoryLoaded = true;
        }

        return $this->categoryId;
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    /** Round a positive bcmath string UP to 2 decimal places. */
    private function ceil2(string $value): string
    {
        $truncated = bcadd($value, '0', 2);

        return bccomp($value, $truncated, 6) === 1 ? bcadd($truncated, '0.01', 2) : $truncated;
    }
}
