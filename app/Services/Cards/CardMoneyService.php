<?php

namespace App\Services\Cards;

use App\Exceptions\VfdNotSentException;
use App\Models\CardOperation;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Models\VfdTransfer;
use App\Models\VirtualCard;
use App\Services\ActivityLogger;
use App\Services\CurrencyConversionService;
use App\Services\TierLimitService;
use App\Services\TransactionHashService;
use App\Services\Vfd\VfdClient;
use App\Services\Vfd\VfdMoveService;
use App\Support\WalletLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Money on cards: create (with first funding), fund, withdraw.
 *
 * Paying (create / fund), under the customer's WalletLock:
 *   dollars  dollar wallet debited                                        -> charged
 *   Naira    Naira wallet debited, then VFD: customer -> corporate account
 *              successful -> charged      failed / not sent -> everything returned
 *              pending    -> reserved: the card is NOT touched; when VFD answers,
 *                            the Naira is returned (sent back if it moved)
 * Then the provider:
 *   successful -> completed
 *   failed     -> refund (dollars back; Naira sent back from the corporate account first)
 *   unknown    -> review: the money stays taken until an admin checks the provider.
 *                 Never refunded automatically, or the customer could be paid twice.
 *
 * Withdraw: the provider first; the dollar wallet is credited (amount - fee)
 * only once the provider confirms. Unknown -> review.
 *
 * Debits are recorded as successful when taken and reversed with a credit,
 * so the ledger always matches the wallet.
 */
class CardMoneyService
{
    public const PURPOSE_PAYMENT = 'card_payment';
    public const PURPOSE_REFUND = 'card_refund';

    private ?int $categoryId = null;
    private bool $categoryLoaded = false;

    public function __construct(
        private CardService $cards,
        private SwychrClient $swychr,
        private CurrencyConversionService $fx,
        private VfdMoveService $moves,
        private VfdClient $vfd,
        private TierLimitService $limits,
        private TransactionHashService $hashes,
    ) {}

    // ═════════════════════════════════════════════════════════════════════
    // Create
    // ═════════════════════════════════════════════════════════════════════

    public function create(User $user, string $cardType, float $fundUsd, string $payWith, ?Request $request = null): CardOperation
    {
        $this->cards->ensureEnabled();

        $cardType = strtoupper($cardType);
        $pricing = $this->cards->pricing();
        $fund = $this->money($fundUsd);

        if (bccomp($fund, $this->money($pricing['min_funding_usd']), 2) < 0 || bccomp($fund, $this->money($pricing['max_funding_usd']), 2) === 1) {
            throw ValidationException::withMessages(['amount' => [
                'The first funding must be between ' . $this->usd($pricing['min_funding_usd']) . ' and ' . $this->usd($pricing['max_funding_usd']) . '.',
            ]]);
        }

        $open = $user->virtualCards()->where('status', '!=', VirtualCard::TERMINATED)->get();

        if ($open->count() >= $pricing['max_active_cards']) {
            throw ValidationException::withMessages(['card_type' => ["You can have up to {$pricing['max_active_cards']} cards."]]);
        }

        if ($open->where('card_type', $cardType)->isNotEmpty()) {
            throw ValidationException::withMessages(['card_type' => ["You already have a {$cardType} card."]]);
        }

        // The cardholder profile exists BEFORE anything is charged.
        $holderId = $this->cards->ensureCardholder($user);
        $fee = $this->money($pricing['creation_fee_usd']);

        return WalletLock::run($user->id, function () use ($user, $cardType, $fund, $fee, $payWith, $holderId, $request) {
            $op = $this->charge($user, CardOperation::CREATE, $fund, $fee, $payWith, null, $cardType, $request);

            if ($op->status !== CardOperation::CHARGED) {
                return $op;
            }

            $result = $this->swychr->issueCard($holderId, (float) $fund, $cardType);

            return $this->afterProvider($op, $result, function (CardOperation $locked) use ($user, $cardType, $result) {
                $card = VirtualCard::create([
                    'user_id' => $user->id,
                    'card_id' => $result['card_id'],
                    'card_type' => $cardType,
                    'masked_pan' => $result['masked_pan'],
                    'expiry' => $result['expiry'],
                    'currency' => $result['currency'] ?? 'USD',
                    'balance' => $result['balance'] ?? $locked->usd_amount,
                    'balance_updated_at' => now(),
                    'status' => VirtualCard::ACTIVE,
                ]);

                $locked->forceFill(['virtual_card_id' => $card->id]);
            });
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Fund
    // ═════════════════════════════════════════════════════════════════════

    public function fund(User $user, VirtualCard $card, float $amountUsd, string $payWith, ?Request $request = null): CardOperation
    {
        $this->cards->ensureEnabled();

        if (!$card->isActive()) {
            throw ValidationException::withMessages(['card' => ['Only an active card can be funded.']]);
        }

        $pricing = $this->cards->pricing();
        $amount = $this->money($amountUsd);

        if (bccomp($amount, '1.00', 2) < 0 || bccomp($amount, $this->money($pricing['max_funding_usd']), 2) === 1) {
            throw ValidationException::withMessages(['amount' => ['You can add between $1.00 and ' . $this->usd($pricing['max_funding_usd']) . ' at once.']]);
        }

        $fee = $this->percent($amount, $pricing['funding_fee_percent']);

        return WalletLock::run($user->id, function () use ($user, $card, $amount, $fee, $payWith, $request) {
            $op = $this->charge($user, CardOperation::FUND, $amount, $fee, $payWith, $card, null, $request);

            if ($op->status !== CardOperation::CHARGED) {
                return $op;
            }

            $result = $this->swychr->fundCard($card->card_id, (float) $amount);

            return $this->afterProvider($op, $result, function () use ($card, $result) {
                $this->cards->rememberBalance($card, $result['balance']);
            });
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Withdraw (card -> dollar wallet)
    // ═════════════════════════════════════════════════════════════════════

    public function withdraw(User $user, VirtualCard $card, float $amountUsd, ?Request $request = null): CardOperation
    {
        $this->cards->ensureEnabled();

        if (!$card->isActive()) {
            throw ValidationException::withMessages(['card' => ['Only an active card can be withdrawn from.']]);
        }

        $amount = $this->money($amountUsd);

        if (bccomp($amount, '1.00', 2) < 0) {
            throw ValidationException::withMessages(['amount' => ['The minimum withdrawal is $1.00.']]);
        }

        $fee = $this->percent($amount, $this->cards->pricing()['withdrawal_fee_percent']);
        $net = bcsub($amount, $fee, 2);

        if (bccomp($net, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => ['This amount is too small to cover the withdrawal fee.']]);
        }

        return WalletLock::run($user->id, function () use ($user, $card, $amount, $fee, $net, $request) {
            $details = $this->swychr->getCardDetails($card->card_id);

            if (!$details['success'] || $details['balance'] === null) {
                throw ValidationException::withMessages(['card' => ['We could not check your card balance. Please try again.']]);
            }

            $this->cards->rememberBalance($card, $details['balance']);

            if ($details['balance'] + 0.005 < (float) $amount) {
                throw ValidationException::withMessages(['amount' => ['Your card has only ' . $this->usd($details['balance']) . '.']]);
            }

            $op = CardOperation::create([
                'user_id' => $user->id,
                'virtual_card_id' => $card->id,
                'reference' => 'CRD-' . Str::upper(Str::random(16)),
                'operation' => CardOperation::WITHDRAW,
                'usd_amount' => $amount,
                'usd_fee' => $fee,
                'usd_total' => $net,
                'status' => CardOperation::PENDING,
            ]);

            $result = $this->swychr->withdrawCard($card->card_id, (float) $amount);
            $op->forceFill(['provider_response' => $result['raw'] ?? null])->save();

            if ($result['outcome'] === 'failed') {
                $op->forceFill(['status' => CardOperation::FAILED, 'failure_reason' => $this->providerReason($result), 'completed_at' => now()])->save();

                return $op->fresh();
            }

            if ($result['outcome'] === 'unknown') {
                return $this->toReview($op, 'Withdrawal: card provider did not confirm');
            }

            DB::transaction(function () use ($op, $card, $result, $request) {
                $locked = User::whereKey($op->user_id)->lockForUpdate()->firstOrFail();
                $o = CardOperation::whereKey($op->id)->lockForUpdate()->firstOrFail();

                if ($o->status !== CardOperation::PENDING) {
                    return;
                }

                $credit = $this->post($locked, 'credit', 'USD', $this->money($o->usd_total), '0.00', $o->reference . '-C',
                    'Withdrew ' . $this->usd($o->usd_amount) . ' from card ending ' . substr((string) $card->masked_pan, -4) . ' (fee ' . $this->usd($o->usd_fee) . ')',
                    'swychr', $request);

                $o->forceFill(['status' => CardOperation::COMPLETED, 'credit_transaction_id' => $credit->id, 'completed_at' => now()])->save();
            });

            $this->cards->rememberBalance($card, $result['balance']);
            $this->log($op->fresh(), 'card_withdrawal', 'Withdrew ' . $this->usd($amount) . ' from a card to the dollar wallet');

            return $op->fresh();
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Admin review (the provider's answer was unclear)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * An admin has checked the provider's dashboard and records what really
     * happened. Only 'review' operations can be resolved, once.
     *
     *   create   happened: the card is added (needs the provider's card id)   did not: refund
     *   fund     happened: completed                                          did not: refund
     *   withdraw happened: the dollar wallet is credited (amount - fee)      did not: nothing moved
     */
    public function resolveReview(CardOperation $op, bool $happened, ?string $providerCardId, \App\Models\Admin $admin, string $notes): CardOperation
    {
        return WalletLock::run($op->user_id, function () use ($op, $happened, $providerCardId, $admin, $notes) {
            $op = $op->fresh();

            if ($op->status !== CardOperation::REVIEW) {
                throw ValidationException::withMessages(['outcome' => ['This operation is no longer waiting for review.']]);
            }

            $stamp = ['reviewed_by_admin_id' => $admin->id, 'review_notes' => mb_substr(trim($notes), 0, 1000), 'reviewed_at' => now()];
            $summary = $happened ? 'confirmed it happened' : 'confirmed it did not happen';

            if (!$happened && $op->operation !== CardOperation::WITHDRAW) {
                $op->forceFill($stamp + ['status' => CardOperation::CHARGED])->save();
                $this->refund($op->fresh(), 'Checked with the card provider: it did not happen.');
                $this->log($op->fresh(), 'card_review_resolved', "Admin {$admin->email} {$summary}; refunded");

                return $op->fresh();
            }

            if ($op->operation === CardOperation::WITHDRAW) {
                DB::transaction(function () use ($op, $happened, $stamp) {
                    $locked = User::whereKey($op->user_id)->lockForUpdate()->firstOrFail();
                    $o = CardOperation::whereKey($op->id)->lockForUpdate()->firstOrFail();

                    if ($o->status !== CardOperation::REVIEW) {
                        return;
                    }

                    if (!$happened) {
                        $o->forceFill($stamp + ['status' => CardOperation::FAILED, 'failure_reason' => 'Checked with the card provider: nothing left the card.', 'completed_at' => now()])->save();

                        return;
                    }

                    $credit = $this->post($locked, 'credit', 'USD', $this->money($o->usd_total), '0.00', $o->reference . '-C',
                        'Withdrew ' . $this->usd($o->usd_amount) . ' from a card (fee ' . $this->usd($o->usd_fee) . ')', 'swychr');

                    $o->forceFill($stamp + ['status' => CardOperation::COMPLETED, 'credit_transaction_id' => $credit->id, 'completed_at' => now()])->save();
                });

                $this->log($op->fresh(), 'card_review_resolved', "Admin {$admin->email} {$summary}");

                return $op->fresh();
            }

            // Create or fund that DID happen at the provider.
            $card = null;

            if ($op->operation === CardOperation::CREATE) {
                $providerCardId = trim((string) $providerCardId);

                if ($providerCardId === '') {
                    throw ValidationException::withMessages(['card_id' => ["Enter the card id from the provider's dashboard."]]);
                }

                if (VirtualCard::where('card_id', $providerCardId)->exists()) {
                    throw ValidationException::withMessages(['card_id' => ['This card is already on SecureVest.']]);
                }

                $details = $this->swychr->getCardDetails($providerCardId);

                if (!$details['success']) {
                    throw ValidationException::withMessages(['card_id' => ['The provider does not know this card id. Check it and try again.']]);
                }

                $card = VirtualCard::create([
                    'user_id' => $op->user_id,
                    'card_id' => $providerCardId,
                    'card_type' => $op->card_type,
                    'masked_pan' => $details['masked_pan'],
                    'expiry' => $details['expiry'],
                    'currency' => $details['currency'] ?? 'USD',
                    'balance' => $details['balance'] ?? $op->usd_amount,
                    'balance_updated_at' => now(),
                    'status' => VirtualCard::ACTIVE,
                ]);
            } elseif ($op->virtual_card_id) {
                $existing = VirtualCard::find($op->virtual_card_id);
                $details = $existing ? $this->swychr->getCardDetails($existing->card_id) : ['success' => false];

                if ($existing && $details['success']) {
                    $this->cards->rememberBalance($existing, $details['balance']);
                }
            }

            $op->forceFill($stamp + [
                'status' => CardOperation::COMPLETED,
                'virtual_card_id' => $card?->id ?? $op->virtual_card_id,
                'completed_at' => now(),
            ])->save();

            $this->log($op->fresh(), 'card_review_resolved', "Admin {$admin->email} {$summary}");

            return $op->fresh();
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Settlement (listener and the cards:settle-operations job)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * A card payment left 'reserved' (VFD had not confirmed). The card was
     * never touched, so the money goes back whichever way VFD answers.
     */
    public function settlePayment(CardOperation $op, VfdTransfer $transfer): void
    {
        if ($op->status !== CardOperation::RESERVED) {
            return;
        }

        if ($transfer->isSuccessful()) {
            $this->refund($op, 'The card was not created or funded because the bank confirmed the payment too late.');
        } elseif ($transfer->isFailed()) {
            $this->reverseLocal($op, $transfer->failure_reason ?: 'The bank did not complete the payment.');
        }
    }

    /** For the job: anything still open a few minutes after it started. */
    public function settleOpen(CardOperation $op): void
    {
        if (in_array($op->status, [CardOperation::RESERVED, CardOperation::CHARGING], true) && $op->vfd_reference) {
            $transfer = VfdTransfer::where('reference', $op->vfd_reference)->first();

            if (!$transfer) {
                // Recorded before sending, so no record = never sent.
                if ($op->created_at->lt(now()->subMinutes(10))) {
                    $this->reverseLocal($op, 'The payment was never sent to the bank.');
                }

                return;
            }

            if ($transfer->isPending()) {
                $transfer = $this->moves->recheck($transfer);
            }

            if ($op->status === CardOperation::CHARGING) {
                $op->forceFill(['status' => CardOperation::RESERVED])->save();
            }

            $this->settlePayment($op->fresh(), $transfer);

            return;
        }

        if ($op->status === CardOperation::REFUND_PENDING) {
            $this->attemptPoolRefund($op);
        }
    }

    // ═════════════════════════════════════════════════════════════════════
    // Paying
    // ═════════════════════════════════════════════════════════════════════

    private function charge(User $user, string $operation, string $principal, string $fee, string $payWith, ?VirtualCard $card, ?string $cardType, ?Request $request): CardOperation
    {
        $total = bcadd($principal, $fee, 2);
        $reference = 'CRD-' . Str::upper(Str::random(16));
        $label = $operation === CardOperation::CREATE ? "New {$cardType} card" : 'Card top-up (ending ' . substr((string) $card?->masked_pan, -4) . ')';
        $ngn = null;
        $rate = null;

        if ($payWith === 'NGN') {
            $rates = $this->fx->rates();

            if (!$rates['available']) {
                throw ValidationException::withMessages(['pay_with' => [$rates['reason'] === 'Dollar conversion is not available yet.'
                    ? 'Paying for cards in Naira is not available yet. Please pay from your dollar balance.'
                    : 'Paying in Naira is paused while rates are updated. Please try again later or pay from your dollar balance.']]);
            }

            $rate = $this->money($rates['buy_rate']);
            $ngn = $this->ceil2(bcmul($total, $rate, 6));

            if (config('vfd.enabled')) {
                $this->precheckCustomer($user, $ngn);
            }
        } elseif ($payWith !== 'USD') {
            throw ValidationException::withMessages(['pay_with' => ['Choose how to pay.']]);
        }

        $useVfd = $payWith === 'NGN' && config('vfd.enabled');

        $op = DB::transaction(function () use ($user, $operation, $principal, $fee, $total, $payWith, $ngn, $rate, $card, $cardType, $reference, $label, $useVfd, $request) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($payWith === 'NGN') {
                $this->limits->assertWithinLimit($locked, (float) $ngn);

                if (bccomp($this->money($locked->ngn_balance), $ngn, 2) < 0) {
                    throw ValidationException::withMessages(['amount' => ['Insufficient Naira balance. You need ₦' . number_format((float) $ngn, 2) . '.']]);
                }

                $debit = $this->post($locked, 'debit', 'NGN', $ngn, '0.00', $reference . '-D',
                    "{$label}: " . $this->usd($principal) . ' + ' . $this->usd($fee) . ' fee at ₦' . number_format((float) $rate, 2) . '/$1', 'vfd', $request);
            } else {
                if (bccomp($this->money($locked->usd_balance), $total, 2) < 0) {
                    throw ValidationException::withMessages(['amount' => ['Insufficient dollar balance. You need ' . $this->usd($total) . '.']]);
                }

                $debit = $this->post($locked, 'debit', 'USD', $principal, $fee, $reference . '-D', "{$label}: " . $this->usd($principal) . ' + ' . $this->usd($fee) . ' fee', 'swychr', $request);
            }

            return CardOperation::create([
                'user_id' => $locked->id,
                'virtual_card_id' => $card?->id,
                'reference' => $reference,
                'operation' => $operation,
                'card_type' => $cardType,
                'usd_amount' => $principal,
                'usd_fee' => $fee,
                'usd_total' => $total,
                'paid_in' => $payWith,
                'ngn_amount' => $ngn,
                'rate' => $rate,
                'status' => $useVfd ? CardOperation::CHARGING : CardOperation::CHARGED,
                'vfd_reference' => $useVfd ? $reference . '-V' : null,
                'debit_transaction_id' => $debit->id,
            ]);
        });

        if (!$useVfd) {
            return $op;
        }

        try {
            $transfer = $this->moves->debitToPool($user->fresh(), $ngn, $op->vfd_reference, self::PURPOSE_PAYMENT, "{$label} {$reference}");
        } catch (VfdNotSentException|\InvalidArgumentException $e) {
            $this->reverseLocal($op, 'The payment was not sent to the bank: ' . $e->getMessage());

            return $op->fresh();
        }

        if ($transfer->isSuccessful()) {
            $op->forceFill(['status' => CardOperation::CHARGED])->save();
        } elseif ($transfer->isFailed()) {
            $this->reverseLocal($op, $transfer->failure_reason ?: 'The bank refused the payment.');
        } else {
            $op->forceFill(['status' => CardOperation::RESERVED])->save();
            Log::warning('Card payment pending at VFD; the card will not be touched', ['reference' => $op->reference]);
        }

        return $op->fresh();
    }

    /** The provider answered a create or fund call. */
    private function afterProvider(CardOperation $op, array $result, callable $onSuccess): CardOperation
    {
        $op->forceFill(['provider_response' => $result['raw'] ?? null])->save();

        if ($result['outcome'] === 'failed') {
            $this->refund($op, $this->providerReason($result));

            return $op->fresh();
        }

        if ($result['outcome'] === 'unknown') {
            return $this->toReview($op, ($op->operation === CardOperation::CREATE ? 'Card creation' : 'Card funding') . ': card provider did not confirm');
        }

        DB::transaction(function () use ($op, $onSuccess) {
            $o = CardOperation::whereKey($op->id)->lockForUpdate()->firstOrFail();

            if ($o->status !== CardOperation::CHARGED) {
                return;
            }

            $onSuccess($o);
            $o->forceFill(['status' => CardOperation::COMPLETED, 'completed_at' => now()])->save();
        });

        $op = $op->fresh();
        $this->log($op, $op->operation === CardOperation::CREATE ? 'card_created' : 'card_funded',
            ($op->operation === CardOperation::CREATE ? "Created a {$op->card_type} card with " : 'Funded a card with ') . $this->usd($op->usd_amount) . ', fee ' . $this->usd($op->usd_fee));

        return $op;
    }

    // ═════════════════════════════════════════════════════════════════════
    // Refunds
    // ═════════════════════════════════════════════════════════════════════

    private function refund(CardOperation $op, string $reason): void
    {
        if ($op->paid_in === 'NGN' && config('vfd.enabled')) {
            $op->forceFill(['status' => CardOperation::REFUND_PENDING, 'failure_reason' => mb_substr($reason, 0, 1000)])->save();
            $this->attemptPoolRefund($op->fresh());

            return;
        }

        $this->reverseLocal($op, $reason);
    }

    /** Naira that reached the corporate account goes back to the customer's VFD account first. */
    private function attemptPoolRefund(CardOperation $op): void
    {
        if ($op->status !== CardOperation::REFUND_PENDING) {
            return;
        }

        $current = $op->refund_vfd_reference ? VfdTransfer::where('reference', $op->refund_vfd_reference)->first() : null;

        if ($current && $current->isPending()) {
            $current = $this->moves->recheck($current);
        }

        if ($current && $current->isSuccessful()) {
            $this->reverseLocal($op, (string) $op->failure_reason, [CardOperation::REFUND_PENDING]);

            return;
        }

        if ($current && $current->isPending()) {
            return; // the listener or the job finishes it
        }

        // None yet, or the last attempt definitely failed: a new reference, so it can never be paid twice.
        $attempt = (int) $op->refund_attempts + 1;
        $reference = $op->reference . '-RF' . $attempt;
        $op->forceFill(['refund_vfd_reference' => $reference, 'refund_attempts' => $attempt])->save();

        try {
            $transfer = $this->moves->creditFromPool(User::findOrFail($op->user_id), $this->money($op->ngn_amount), $reference, self::PURPOSE_REFUND, 'Card refund ' . $op->reference);
        } catch (VfdNotSentException|\InvalidArgumentException $e) {
            Log::warning('Card refund not sent; will retry', ['reference' => $op->reference, 'error' => $e->getMessage()]);

            return;
        }

        if ($transfer->isSuccessful()) {
            $this->reverseLocal($op->fresh(), (string) $op->failure_reason, [CardOperation::REFUND_PENDING]);
        } elseif ($transfer->isFailed()) {
            Log::critical('Card refund from the corporate account failed; will retry', ['reference' => $op->reference, 'reason' => $transfer->failure_reason]);
        }
    }

    /** Give back what was taken from the wallet, exactly once. */
    public function reverseLocal(CardOperation $op, string $reason, array $from = [CardOperation::CHARGING, CardOperation::RESERVED, CardOperation::CHARGED, CardOperation::REFUND_PENDING]): void
    {
        DB::transaction(function () use ($op, $reason, $from) {
            $locked = User::whereKey($op->user_id)->lockForUpdate()->firstOrFail();
            $o = CardOperation::whereKey($op->id)->lockForUpdate()->firstOrFail();

            if (!in_array($o->status, $from, true) || !$o->debit_transaction_id) {
                return;
            }

            $refund = $o->paid_in === 'NGN'
                ? $this->post($locked, 'credit', 'NGN', $this->money($o->ngn_amount), '0.00', $o->reference . '-R', 'Refund: card payment ' . $o->reference, 'vfd')
                : $this->post($locked, 'credit', 'USD', $this->money($o->usd_total), '0.00', $o->reference . '-R', 'Refund: card payment ' . $o->reference, 'swychr');

            $o->forceFill([
                'status' => CardOperation::REVERSED,
                'reversal_transaction_id' => $refund->id,
                'failure_reason' => mb_substr($reason, 0, 1000),
                'completed_at' => now(),
            ])->save();
        });

        $this->log($op->fresh(), 'card_payment_refunded', 'Card payment refunded: ' . $reason);
    }

    private function toReview(CardOperation $op, string $what): CardOperation
    {
        $op->forceFill(['status' => CardOperation::REVIEW])->save();

        Log::critical("{$what}; held for an admin to check the provider", [
            'reference' => $op->reference,
            'user_id' => $op->user_id,
            'operation' => $op->operation,
            'usd_amount' => (string) $op->usd_amount,
        ]);

        return $op->fresh();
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
            throw ValidationException::withMessages(['amount' => ['Insufficient Naira balance.']]);
        }
    }

    /** Moves one currency on the locked user and records it, hash-chained. Debit total = amount + fee. */
    private function post(User $locked, string $type, string $currency, string $amount, string $fee, string $reference, string $narration, string $provider, ?Request $request = null): Transaction
    {
        $total = $type === 'debit' ? bcadd($amount, $fee, 2) : $amount;
        $ngnBefore = $this->money($locked->ngn_balance);
        $usdBefore = $this->money($locked->usd_balance);
        $apply = fn (string $balance) => $type === 'credit' ? bcadd($balance, $total, 2) : bcsub($balance, $total, 2);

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
            'fee' => $type === 'debit' ? $fee : '0.00',
            'total_amount' => $total,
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

    private function providerReason(array $result): string
    {
        return 'The card provider refused' . (!empty($result['message']) ? ': ' . mb_substr((string) $result['message'], 0, 200) : '.');
    }

    private function log(CardOperation $op, string $action, string $description): void
    {
        ActivityLogger::log(
            userId: $op->user_id,
            action: $action,
            description: $description,
            metadata: ['card_operation_id' => $op->id, 'reference' => $op->reference, 'status' => $op->status],
        );
    }

    private function categoryId(): ?int
    {
        if (!$this->categoryLoaded) {
            $this->categoryId = TransactionCategory::where('slug', 'cards')->value('id');
            $this->categoryLoaded = true;
        }

        return $this->categoryId;
    }

    private function percent(string $amount, float $percent): string
    {
        return $this->money(round((float) $amount * max(0, $percent) / 100, 2));
    }

    private function usd(mixed $amount): string
    {
        return '$' . number_format((float) $amount, 2);
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function ceil2(string $value): string
    {
        $truncated = bcadd($value, '0', 2);

        return bccomp($value, $truncated, 6) === 1 ? bcadd($truncated, '0.01', 2) : $truncated;
    }
}
