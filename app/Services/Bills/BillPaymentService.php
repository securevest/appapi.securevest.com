<?php

namespace App\Services\Bills;

use App\Exceptions\VfdNotSentException;
use App\Models\Admin;
use App\Models\BillBeneficiary;
use App\Models\BillPayment;
use App\Models\BillPlan;
use App\Models\BillProvider;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Models\User;
use App\Models\VfdTransfer;
use App\Services\ActivityLogger;
use App\Services\TierLimitService;
use App\Services\TransactionHashService;
use App\Services\Vfd\VfdMoveService;
use App\Support\WalletLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Airtime, data, electricity and cable TV, the DuraPay way, on SecureVest's ledger.
 *
 *   1. The price comes from SecureVest: data from the plans file (cost + markup),
 *      cable from bill_plans. Meter and smart card are checked again here.
 *   2. Under the customer's WalletLock: daily limit, balance, wallet debited
 *      (recorded as successful), then VFD: customer's account -> corporate account.
 *        successful         -> charged, buy it
 *        failed / not sent  -> everything returned
 *        pending            -> reserved: NOT bought; when VFD answers the money goes back
 *   3. The provider:
 *        successful -> completed
 *        failed     -> refund (sent back from the corporate account first, then the wallet)
 *        unknown    -> review: the money stays taken until an admin checks the provider.
 *                      Never refunded automatically, or the customer could be paid twice.
 *
 * With VFD switched off, only the wallet moves.
 */
class BillPaymentService
{
    public const PURPOSE_PAYMENT = 'bill_payment';
    public const PURPOSE_REFUND = 'bill_refund';

    private array $categoryIds = [];

    public function __construct(
        private BillProviderClient $client,
        private DataPlanService $dataPlans,
        private VfdMoveService $moves,
        private TierLimitService $limits,
        private TransactionHashService $hashes,
    ) {}

    // ═════════════════════════════════════════════════════════════════════
    // Paying
    // ═════════════════════════════════════════════════════════════════════

    /**
     * $data (already validated): type, provider (code), recipient, and
     *   airtime: amount | data: bundle_id | electricity: amount, meter_type | cable: plan_id
     *   optional save_beneficiary
     */
    public function pay(User $user, array $data, ?string $idempotencyKey = null, ?Request $request = null): BillPayment
    {
        $reference = $idempotencyKey
            ? 'BILL-' . strtoupper(substr(hash('sha256', $user->id . '|bill|' . $idempotencyKey), 0, 16))
            : 'BILL-' . Str::upper(Str::random(16));

        if ($existing = BillPayment::where('reference', $reference)->where('user_id', $user->id)->first()) {
            return $existing;
        }

        // Outside the lock: may call the provider to check a meter or smart card.
        $order = $this->order($user, $data);

        return WalletLock::run($user->id, function () use ($user, $order, $reference, $data, $request) {
            if ($existing = BillPayment::where('reference', $reference)->where('user_id', $user->id)->first()) {
                return $existing;
            }

            $bill = $this->charge($user, $order, $reference, $request);

            if ($bill->status !== BillPayment::CHARGED) {
                return $bill;
            }

            return $this->deliver($bill, (bool) ($data['save_beneficiary'] ?? false));
        });
    }

    /** What is being bought and its price, decided here and never by the app. */
    private function order(User $user, array $data): array
    {
        $type = $data['type'];

        $provider = BillProvider::where('category', $type)->where('code', $data['provider'])->first();

        if (!$provider || !$provider->is_active) {
            throw ValidationException::withMessages(['provider' => ['This provider is not available right now.']]);
        }

        $ext = (array) $provider->external_reference;
        $recipient = trim((string) $data['recipient']);

        $order = [
            'type' => $type,
            'provider' => $provider,
            'recipient' => $recipient,
            'plan_name' => null,
            'plan_code' => null,
            'meter_type' => null,
            'customer_name' => null,
            'cost_price' => null,
        ];

        switch ($type) {
            case 'airtime':
                $amount = $this->money($data['amount']);
                $min = (float) config('bills.limits.airtime_min', 50);
                $max = (float) config('bills.limits.airtime_max', 50000);

                if ((float) $amount < $min || (float) $amount > $max) {
                    throw ValidationException::withMessages(['amount' => ['Airtime must be between ₦' . number_format($min) . ' and ₦' . number_format($max) . '.']]);
                }

                return $order + [
                    'amount' => $amount,
                    'narration' => "{$provider->name} airtime for {$recipient}",
                ];

            case 'data':
                $bundle = $this->dataPlans->find((int) $data['bundle_id']);

                if (!$bundle || $bundle['network'] !== $this->network($provider)) {
                    throw ValidationException::withMessages(['bundle_id' => ['This data plan is no longer available. Please pick another.']]);
                }

                return array_merge($order, [
                    'amount' => $this->money($bundle['price']),
                    'cost_price' => $this->money($bundle['cost_price']),
                    'plan_name' => $bundle['name'],
                    'plan_code' => $bundle['provider_plan_code'],
                    'narration' => "{$bundle['network']} {$bundle['size']} ({$bundle['validity']}) for {$recipient}",
                ]);

            case 'electricity':
                $amount = $this->money($data['amount']);
                $min = (float) config('bills.limits.electricity_min', 500);
                $max = (float) config('bills.limits.electricity_max', 500000);

                if ((float) $amount < $min || (float) $amount > $max) {
                    throw ValidationException::withMessages(['amount' => ['Electricity must be between ₦' . number_format($min) . ' and ₦' . number_format($max) . '.']]);
                }

                $meter = $this->client->validateMeter($recipient, (string) ($ext['disco_name'] ?? $provider->code), $data['meter_type']);

                if (!$meter['valid']) {
                    throw ValidationException::withMessages(['recipient' => [$meter['message']]]);
                }

                return array_merge($order, [
                    'amount' => $amount,
                    'meter_type' => $data['meter_type'],
                    'customer_name' => mb_substr((string) $meter['name'], 0, 150),
                    'narration' => "{$provider->name} electricity for meter {$recipient}",
                ]);

            case 'cable':
                $plan = BillPlan::where('bill_provider_id', $provider->id)->where('is_active', true)->find((int) $data['plan_id']);
                $planCode = $plan ? ($plan->external_reference['cableplan_id'] ?? null) : null;

                if (!$plan || (float) $plan->price <= 0 || $planCode === null) {
                    throw ValidationException::withMessages(['plan_id' => ['This package is not available right now.']]);
                }

                $card = $this->client->validateSmartCard($recipient, $this->cableName($provider));

                if (!$card['valid']) {
                    throw ValidationException::withMessages(['recipient' => [$card['message']]]);
                }

                return array_merge($order, [
                    'amount' => $this->money($plan->price),
                    'plan_name' => $plan->name,
                    'plan_code' => (string) $planCode,
                    'customer_name' => mb_substr((string) $card['name'], 0, 150),
                    'narration' => "{$provider->name} {$plan->name} for card {$recipient}",
                ]);
        }

        throw ValidationException::withMessages(['type' => ['Unsupported bill type.']]);
    }

    private function charge(User $user, array $order, string $reference, ?Request $request): BillPayment
    {
        $useVfd = (bool) config('vfd.enabled');

        if ($useVfd && empty($user->vfd_account_number)) {
            throw ValidationException::withMessages(['amount' => ['Your account is not ready yet. Please complete identity verification first.']]);
        }

        $bill = DB::transaction(function () use ($user, $order, $reference, $useVfd, $request) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $amount = $order['amount'];

            $this->limits->assertWithinLimit($locked, (float) $amount);

            if (bccomp($this->money($locked->ngn_balance), $amount, 2) < 0) {
                throw ValidationException::withMessages(['amount' => ['Insufficient wallet balance.']]);
            }

            $debit = $this->post($locked, $order['type'], 'debit', $amount, $reference . '-D', $order['narration'], $request);

            return BillPayment::create([
                'user_id' => $locked->id,
                'transaction_id' => $debit->id,
                'reference' => $reference,
                'type' => $order['type'],
                'provider' => $order['provider']->code,
                'bill_provider_id' => $order['provider']->id,
                'recipient' => $order['recipient'],
                'customer_name' => $order['customer_name'],
                'plan_name' => $order['plan_name'],
                'plan_code' => $order['plan_code'],
                'meter_type' => $order['meter_type'],
                'amount' => $amount,
                'cost_price' => $order['cost_price'],
                'status' => $useVfd ? BillPayment::CHARGING : BillPayment::CHARGED,
                'vfd_reference' => $useVfd ? $reference . '-V' : null,
            ]);
        });

        if (!$useVfd) {
            return $bill;
        }

        try {
            $transfer = $this->moves->debitToPool($user->fresh(), $bill->amount, $bill->vfd_reference, self::PURPOSE_PAYMENT, $order['narration']);
        } catch (VfdNotSentException|\InvalidArgumentException $e) {
            $this->reverseLocal($bill, 'The payment was not sent to the bank: ' . $e->getMessage());

            return $bill->fresh();
        }

        if ($transfer->isSuccessful()) {
            $bill->forceFill(['status' => BillPayment::CHARGED])->save();
        } elseif ($transfer->isFailed()) {
            $this->reverseLocal($bill, $transfer->failure_reason ?: 'The bank refused the payment.');
        } else {
            $bill->forceFill(['status' => BillPayment::RESERVED])->save();
            Log::warning('Bill payment pending at VFD; the bill will not be bought', ['reference' => $bill->reference]);
        }

        return $bill->fresh();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Buying from the provider
    // ═════════════════════════════════════════════════════════════════════

    private function deliver(BillPayment $bill, bool $saveBeneficiary): BillPayment
    {
        $provider = BillProvider::find($bill->bill_provider_id);
        $ext = (array) $provider?->external_reference;

        $result = match ($bill->type) {
            'airtime' => $this->client->buyAirtime($this->network($provider), $bill->recipient, $this->money($bill->amount), $bill->reference,
                isset($ext['network_id']) ? (int) $ext['network_id'] : null),
            'data' => $this->client->buyData($this->network($provider), $bill->recipient, (string) $bill->plan_code, $bill->reference),
            'electricity' => $this->client->buyElectricity($ext['disco_id'] ?? ($ext['disco_name'] ?? $bill->provider), $this->money($bill->amount),
                $bill->recipient, (string) $bill->meter_type, (string) User::whereKey($bill->user_id)->value('phone_number'), $bill->reference),
            'cable' => $this->client->buyCable($this->cableName($provider), (string) $bill->plan_code, $bill->recipient, $bill->reference),
        };

        $bill->forceFill(['provider_response' => $this->redact($result['raw'])])->save();

        if ($result['outcome'] === 'failed') {
            if ($bill->type === 'data') {
                $this->dataPlans->flush(); // a refused plan may have been withdrawn
            }

            $this->refund($bill->fresh(), 'The provider refused' . ($result['message'] ? ': ' . mb_substr($result['message'], 0, 200) : '.'));

            return $bill->fresh();
        }

        if ($result['outcome'] === 'unknown') {
            return $this->toReview($bill, ucfirst($bill->type) . ': the provider did not confirm');
        }

        $cost = $result['cost'] !== null ? $this->money($result['cost']) : $bill->cost_price;

        DB::transaction(function () use ($bill, $result, $cost) {
            $b = BillPayment::whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if ($b->status !== BillPayment::CHARGED) {
                return;
            }

            $b->forceFill([
                'status' => BillPayment::COMPLETED,
                'provider_reference' => $result['reference'],
                'token' => $result['token'] ? mb_substr($result['token'], 0, 100) : null,
                'cost_price' => $cost,
                'profit' => $cost !== null ? bcsub($this->money($b->amount), $this->money($cost), 2) : null,
                'completed_at' => now(),
            ])->save();
        });

        $bill = $bill->fresh();

        if ($bill->profit !== null && bccomp((string) $bill->profit, '0', 2) < 0) {
            Log::warning('Bill sold below cost: the provider price may have changed', ['reference' => $bill->reference, 'amount' => (string) $bill->amount, 'cost' => (string) $bill->cost_price]);

            if ($bill->type === 'data') {
                $this->dataPlans->flush();
            }
        }

        if ($saveBeneficiary && in_array($bill->type, ['airtime', 'data'], true)) {
            BillBeneficiary::updateOrCreate(
                ['user_id' => $bill->user_id, 'type' => $bill->type, 'recipient' => $bill->recipient],
                ['provider' => $bill->provider, 'last_used_at' => now()],
            );
        }

        $this->log($bill, 'bill_payment', 'Paid ₦' . number_format((float) $bill->amount, 2) . " for {$bill->type} ({$bill->provider})");

        return $bill;
    }

    // ═════════════════════════════════════════════════════════════════════
    // Admin review (the provider's answer was unclear)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * An admin has checked the provider's dashboard and records what really happened.
     *   happened     -> completed (with the electricity token, if one was issued)
     *   did not      -> refunded
     */
    public function resolveReview(BillPayment $bill, bool $happened, Admin $admin, string $notes, ?string $token = null): BillPayment
    {
        return WalletLock::run($bill->user_id, function () use ($bill, $happened, $admin, $notes, $token) {
            $bill = $bill->fresh();

            if ($bill->status !== BillPayment::REVIEW) {
                throw ValidationException::withMessages(['outcome' => ['This bill is no longer waiting for review.']]);
            }

            $stamp = ['reviewed_by_admin_id' => $admin->id, 'review_notes' => mb_substr(trim($notes), 0, 1000), 'reviewed_at' => now()];

            if (!$happened) {
                $bill->forceFill($stamp + ['status' => BillPayment::CHARGED])->save();
                $this->refund($bill->fresh(), 'Checked with the provider: it was not delivered.');
                $this->log($bill->fresh(), 'bill_review_resolved', "Admin {$admin->email} confirmed it was not delivered; refunded");

                return $bill->fresh();
            }

            $token = $token !== null ? trim($token) : null;

            $bill->forceFill($stamp + [
                'status' => BillPayment::COMPLETED,
                'token' => $token !== '' && $token !== null ? mb_substr($token, 0, 100) : $bill->token,
                'completed_at' => now(),
            ])->save();

            $this->log($bill->fresh(), 'bill_review_resolved', "Admin {$admin->email} confirmed it was delivered");

            return $bill->fresh();
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // Settlement (listener and the bills:resolve-pending job)
    // ═════════════════════════════════════════════════════════════════════

    /** A payment left 'reserved'. The bill was never bought, so the money goes back whichever way VFD answers. */
    public function settlePayment(BillPayment $bill, VfdTransfer $transfer): void
    {
        if ($bill->status !== BillPayment::RESERVED) {
            return;
        }

        if ($transfer->isSuccessful()) {
            $this->refund($bill, 'Not bought because the bank confirmed the payment too late.');
        } elseif ($transfer->isFailed()) {
            $this->reverseLocal($bill, $transfer->failure_reason ?: 'The bank did not complete the payment.');
        }
    }

    /** For the job: anything still open a few minutes after it started. */
    public function settleOpen(BillPayment $bill): void
    {
        if (in_array($bill->status, [BillPayment::RESERVED, BillPayment::CHARGING], true) && $bill->vfd_reference) {
            $transfer = VfdTransfer::where('reference', $bill->vfd_reference)->first();

            if (!$transfer) {
                // Recorded before sending, so no record = never sent.
                if ($bill->created_at->lt(now()->subMinutes(10))) {
                    $this->reverseLocal($bill, 'The payment was never sent to the bank.');
                }

                return;
            }

            if ($transfer->isPending()) {
                $transfer = $this->moves->recheck($transfer);
            }

            if ($bill->status === BillPayment::CHARGING) {
                $bill->forceFill(['status' => BillPayment::RESERVED])->save();
            }

            $this->settlePayment($bill->fresh(), $transfer);

            return;
        }

        if ($bill->status === BillPayment::REFUND_PENDING) {
            $this->attemptPoolRefund($bill);

            return;
        }

        // Charged but never finished (the request died while buying): only the provider knows.
        if ($bill->status === BillPayment::CHARGED && $bill->updated_at->lt(now()->subMinutes(10))) {
            $this->toReview($bill, ucfirst($bill->type) . ': stopped while buying from the provider');
        }
    }

    // ═════════════════════════════════════════════════════════════════════
    // Refunds
    // ═════════════════════════════════════════════════════════════════════

    private function refund(BillPayment $bill, string $reason): void
    {
        if ($bill->vfd_reference && config('vfd.enabled')) {
            $bill->forceFill(['status' => BillPayment::REFUND_PENDING, 'failure_reason' => mb_substr($reason, 0, 1000)])->save();
            $this->attemptPoolRefund($bill->fresh());

            return;
        }

        $this->reverseLocal($bill, $reason);
    }

    /** Naira that reached the corporate account goes back to the customer's VFD account first. */
    private function attemptPoolRefund(BillPayment $bill): void
    {
        if ($bill->status !== BillPayment::REFUND_PENDING) {
            return;
        }

        $current = $bill->refund_vfd_reference ? VfdTransfer::where('reference', $bill->refund_vfd_reference)->first() : null;

        if ($current && $current->isPending()) {
            $current = $this->moves->recheck($current);
        }

        if ($current && $current->isSuccessful()) {
            $this->reverseLocal($bill, (string) $bill->failure_reason, [BillPayment::REFUND_PENDING]);

            return;
        }

        if ($current && $current->isPending()) {
            return; // the listener or the job finishes it
        }

        // None yet, or the last attempt definitely failed: a new reference, so it can never be paid twice.
        $attempt = (int) $bill->refund_attempts + 1;
        $reference = $bill->reference . '-RF' . $attempt;
        $bill->forceFill(['refund_vfd_reference' => $reference, 'refund_attempts' => $attempt])->save();

        try {
            $transfer = $this->moves->creditFromPool(User::findOrFail($bill->user_id), $this->money($bill->amount), $reference, self::PURPOSE_REFUND, ucfirst($bill->type) . ' refund ' . $bill->reference);
        } catch (VfdNotSentException|\InvalidArgumentException $e) {
            Log::warning('Bill refund not sent; will retry', ['reference' => $bill->reference, 'error' => $e->getMessage()]);

            return;
        }

        if ($transfer->isSuccessful()) {
            $this->reverseLocal($bill->fresh(), (string) $bill->failure_reason, [BillPayment::REFUND_PENDING]);
        } elseif ($transfer->isFailed()) {
            Log::critical('Bill refund from the corporate account failed; will retry', ['reference' => $bill->reference, 'reason' => $transfer->failure_reason]);
        }
    }

    /** Give back what was taken from the wallet, exactly once. */
    public function reverseLocal(BillPayment $bill, string $reason, array $from = [BillPayment::CHARGING, BillPayment::RESERVED, BillPayment::CHARGED, BillPayment::REFUND_PENDING]): void
    {
        DB::transaction(function () use ($bill, $reason, $from) {
            $locked = User::whereKey($bill->user_id)->lockForUpdate()->firstOrFail();
            $b = BillPayment::whereKey($bill->id)->lockForUpdate()->firstOrFail();

            if (!in_array($b->status, $from, true)) {
                return;
            }

            $refund = $this->post($locked, $b->type, 'credit', $this->money($b->amount), $b->reference . '-R', 'Refund: ' . $b->type . ' ' . $b->reference);

            $b->forceFill([
                'status' => BillPayment::REVERSED,
                'reversal_transaction_id' => $refund->id,
                'failure_reason' => mb_substr($reason, 0, 1000),
                'completed_at' => now(),
            ])->save();
        });

        $this->log($bill->fresh(), 'bill_payment_refunded', 'Bill payment refunded: ' . $reason);
    }

    private function toReview(BillPayment $bill, string $what): BillPayment
    {
        $bill->forceFill(['status' => BillPayment::REVIEW, 'failure_reason' => $what])->save();

        Log::critical("{$what}; held for an admin to check the provider", [
            'reference' => $bill->reference,
            'user_id' => $bill->user_id,
            'type' => $bill->type,
            'amount' => (string) $bill->amount,
        ]);

        return $bill->fresh();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════

    /** Moves the Naira wallet on the locked user and records it, hash-chained. */
    private function post(User $locked, string $billType, string $type, string $amount, string $reference, string $narration, ?Request $request = null): Transaction
    {
        $before = $this->money($locked->ngn_balance);
        $after = $type === 'credit' ? bcadd($before, $amount, 2) : bcsub($before, $amount, 2);

        $locked->forceFill(['ngn_balance' => $after])->save();

        $txn = Transaction::create([
            'reference' => $reference,
            'user_id' => $locked->id,
            'transaction_category_id' => $this->categoryId($billType),
            'type' => $type,
            'channel' => 'app',
            'currency' => 'NGN',
            'amount' => $amount,
            'fee' => '0.00',
            'total_amount' => $amount,
            'ngn_balance_before' => $before,
            'ngn_balance_after' => $after,
            'usd_balance_before' => $locked->usd_balance,
            'usd_balance_after' => $locked->usd_balance,
            'status' => 'successful',
            'initiated_at' => now(),
            'completed_at' => now(),
            'provider' => $billType === 'airtime' ? 'datastation' : 'mostcheapest',
            'provider_reference' => preg_replace('/-[DR]$/', '', $reference),
            'narration' => mb_substr($narration, 0, 255),
            'ip_address' => $request?->ip(),
        ]);

        $this->hashes->chainAndSave($txn);

        return $txn;
    }

    /** MTN, GLO, AIRTEL or 9MOBILE for an airtime or data provider. */
    public function network(?BillProvider $provider): string
    {
        $ext = (array) $provider?->external_reference;

        return DataPlanService::normaliseNetwork((string) ($ext['network'] ?? $provider?->code)) ?? '';
    }

    private function cableName(?BillProvider $provider): string
    {
        $ext = (array) $provider?->external_reference;

        return (string) ($ext['cablename'] ?? $ext['cablename_id'] ?? $provider?->code);
    }

    /** Keep what helps an admin; drop anything that looks like a credential. */
    private function redact(mixed $raw): mixed
    {
        if (!is_array($raw)) {
            return $raw;
        }

        foreach ($raw as $key => $value) {
            if (is_string($key) && preg_match('/token$|key|secret|password|authorization/i', $key) && !in_array(strtolower($key), ['token', 'purchased_code'], true)) {
                $raw[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $raw[$key] = $this->redact($value);
            }
        }

        return $raw;
    }

    private function log(BillPayment $bill, string $action, string $description): void
    {
        ActivityLogger::log(
            userId: $bill->user_id,
            action: $action,
            description: $description,
            metadata: ['bill_payment_id' => $bill->id, 'reference' => $bill->reference, 'status' => $bill->status],
        );
    }

    private function categoryId(string $type): ?int
    {
        if (!array_key_exists($type, $this->categoryIds)) {
            $this->categoryIds[$type] = TransactionCategory::where('slug', $type)->value('id');
        }

        return $this->categoryIds[$type];
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
