<?php

namespace App\Services;

use App\Exceptions\VfdNotSentException;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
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
 * Every naira moving between a wallet and savings, with the real money moving
 * between the customer's VFD account and the SecureVest corporate account.
 *
 * IN  (wallet -> plan):   create Fixed/Flexi, top-up, contribution
 *   1. WalletLock  2. VFD balance pre-check (customer account)  3. reserve: debit the wallet
 *   4. VFD debitToPool  5. successful: credit/create the plan | failed: return to wallet | pending: settle later
 *
 * OUT (plan -> wallet):   withdrawal, maturity
 *   1. WalletLock  2. VFD balance pre-check (corporate account)  3. reserve: reduce the plan
 *   4. VFD creditFromPool  5. successful: credit the wallet | failed: restore the plan | pending: settle later
 *
 * The pre-check means a shortfall is refused before anything is recorded.
 * Money IN counts towards the customer's daily limit (refused above it, and
 * refused on Tier 0). It doesn't change wallet + savings, so the maximum
 * balance isn't affected.
 * Penalties and withholding tax never leave the corporate account.
 * Finishing steps lock the rows and run only from 'reserved', so a movement
 * is finished exactly once, whether by the request or by the settlement job.
 * With VFD_ENABLED=false, steps 2 and 4 are skipped and step 5 runs straight away.
 */
class SavingsFunding
{
    public const PURPOSE_IN = 'savings_deposit';
    public const PURPOSE_OUT = 'savings_withdrawal';

    public const OPERATIONS = ['create_fixed', 'create_flexi', 'top_up', 'contribution'];

    public function __construct(
        private SavingsLedger $ledger,
        private VfdMoveService $moves,
        private VfdClient $vfd,
        private SavingsSettingsService $settings,
        private TierLimitService $limits,
    ) {}

    // ═════════════════════════════════════════════════════════════════════
    // IN: wallet -> savings
    // ═════════════════════════════════════════════════════════════════════

    /**
     * @param string $field  validation field name for error messages
     * @throws ValidationException  insufficient balance, bank unreachable, or the plan can't take money
     * @throws \App\Exceptions\WalletBusyException
     */
    public function start(
        User $user,
        string $operation,
        float $amount,
        array $payload,
        ?int $planId,
        string $narration,
        ?Request $request = null,
        string $field = 'amount',
    ): SavingsMovement {
        if (!in_array($operation, self::OPERATIONS, true)) {
            throw new \InvalidArgumentException("Unknown savings operation: {$operation}");
        }

        $amount = round($amount, 2);

        if ($amount <= 0) {
            throw ValidationException::withMessages([$field => ['Amount must be greater than zero.']]);
        }

        return WalletLock::run($user->id, function () use ($user, $operation, $amount, $payload, $planId, $narration, $request, $field) {
            if (config('vfd.enabled')) {
                $this->precheckCustomer($user, $this->amountToCheck($operation, $amount, $planId), $field);
            }

            $movement = $this->reserve($user, $operation, $amount, $payload, $planId, $narration, $request, $field);

            if (!config('vfd.enabled')) {
                $this->complete($movement, $request);

                return $movement->fresh();
            }

            try {
                $transfer = $this->moves->debitToPool($user->fresh(), (string) $movement->amount, $movement->reference, self::PURPOSE_IN, $narration);
            } catch (VfdNotSentException|\InvalidArgumentException $e) {
                $this->reverse($movement, 'Not sent to the bank: ' . $e->getMessage(), $request);

                return $movement->fresh();
            }

            $this->settle($movement, $transfer, $request);

            return $movement->fresh();
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // OUT: savings -> wallet
    // ═════════════════════════════════════════════════════════════════════

    /**
     * @throws ValidationException  plan can't be withdrawn from, bad amount, or payouts unavailable
     * @throws \App\Exceptions\WalletBusyException
     */
    public function withdraw(User $user, int $planId, ?float $requestedAmount = null, ?Request $request = null): SavingsMovement
    {
        return $this->startOut(
            $user,
            $planId,
            'withdrawal',
            fn (SavingsPlan $plan) => $this->withdrawalChange($plan, $requestedAmount),
            // The payout can't be more than this (tax and penalty only reduce it).
            fn (SavingsPlan $plan) => $requestedAmount !== null ? round($requestedAmount, 2) : (float) $plan->saved_amount,
            $request,
        );
    }

    /**
     * Pays out a matured Fixed plan that does NOT auto-renew.
     *
     * @throws ValidationException  not due, auto-renewing, or payouts unavailable
     * @throws \App\Exceptions\WalletBusyException
     */
    public function mature(User $user, int $planId): SavingsMovement
    {
        return $this->startOut(
            $user,
            $planId,
            'maturity',
            fn (SavingsPlan $plan) => $this->maturityChange($plan),
            fn (SavingsPlan $plan) => $this->maturityPayout($plan)['total'],
        );
    }

    /** Principal + interest after withholding tax for a matured Fixed plan. */
    public function maturityPayout(SavingsPlan $plan): array
    {
        $principal = (float) $plan->principal_amount;
        $rate = $plan->interest_disabled ? 0.0 : (float) $plan->interest_rate;
        $tenureDays = (int) $plan->tenure_days;
        $taxRate = $this->settings->get('withholding_tax_rate', 10.0) / 100;

        $interestBeforeTax = $principal * ($rate / 100) * ($tenureDays / 365);
        $tax = $plan->interest_disabled ? 0.0 : $interestBeforeTax * $taxRate;
        $interestAfterTax = round($interestBeforeTax - $tax, 2);

        return [
            'principal' => $principal,
            'interest' => $interestAfterTax,
            'tax' => round($tax, 2),
            'total' => round($principal + $interestAfterTax, 2),
        ];
    }

    // ═════════════════════════════════════════════════════════════════════
    // Settlement (request, or VfdTransferSettled listener)
    // ═════════════════════════════════════════════════════════════════════

    /** Applies a VFD outcome. Safe to call repeatedly. */
    public function settle(SavingsMovement $movement, VfdTransfer $transfer, ?Request $request = null): void
    {
        $reason = $transfer->failure_reason ?: 'The bank did not move the money.';

        if ($movement->direction === 'out') {
            if ($transfer->isSuccessful()) {
                $this->completeOut($movement, $request);
            } elseif ($transfer->isFailed()) {
                $this->restoreOut($movement, $reason);
            }

            return;
        }

        if ($transfer->isSuccessful()) {
            $this->complete($movement, $request);
        } elseif ($transfer->isFailed()) {
            $this->reverse($movement, $reason, $request);
        }
        // Pending: the settlement job finishes it.
    }

    /** IN succeeded: create or credit the plan. */
    public function complete(SavingsMovement $movement, ?Request $request = null): void
    {
        DB::transaction(function () use ($movement, $request) {
            // Lock order: user, then plan, then movement.
            $user = User::whereKey($movement->user_id)->lockForUpdate()->firstOrFail();
            $plan = $movement->savings_plan_id
                ? SavingsPlan::whereKey($movement->savings_plan_id)->lockForUpdate()->first()
                : null;
            $m = SavingsMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($m->status !== SavingsMovement::RESERVED || $m->direction !== 'in') {
                return;
            }

            $amount = (float) $m->amount;
            $p = $m->payload ?? [];

            switch ($m->operation) {
                case 'create_fixed':
                    $tenure = (int) $p['tenure_days'];
                    $plan = SavingsPlan::create([
                        'user_id' => $user->id,
                        'type' => 'fixed',
                        'title' => $p['title'],
                        'currency' => 'NGN',
                        'saved_amount' => $amount,
                        'principal_amount' => $amount,
                        'interest_rate' => $p['interest_rate'],
                        'interest_disabled' => (bool) $p['interest_disabled'],
                        'tenure_days' => $tenure,
                        'start_date' => now()->toDateString(),
                        'maturity_date' => now()->addDays($tenure)->toDateString(),
                        'auto_renew' => (bool) $p['auto_renew'],
                        'is_locked' => true,
                        'status' => 'active',
                    ]);
                    break;

                case 'create_flexi':
                    $autoSave = (bool) ($p['auto_debit'] ?? false);
                    $plan = SavingsPlan::create([
                        'user_id' => $user->id,
                        'type' => 'flexi',
                        'title' => $p['title'],
                        'currency' => 'NGN',
                        'saved_amount' => $amount,
                        'interest_rate' => $p['interest_rate'],
                        'interest_disabled' => (bool) $p['interest_disabled'],
                        'frequency' => $autoSave ? ($p['frequency'] ?? null) : null,
                        'contribution_amount' => $autoSave ? ($p['contribution_amount'] ?? null) : null,
                        'next_contribution_date' => $autoSave ? now()->addDay()->toDateString() : null,
                        'auto_debit' => $autoSave,
                        'status' => 'active',
                    ]);
                    break;

                case 'top_up':
                case 'contribution':
                    if (!$plan || $plan->status !== 'active') {
                        // The money is in the corporate account but the plan can't take it.
                        $m->forceFill([
                            'status' => SavingsMovement::REVIEW,
                            'failure_reason' => 'Money reached savings but the plan is no longer active. Finance must return it to the customer.',
                        ])->save();

                        Log::critical('Savings movement needs review: plan not active', ['movement_id' => $m->id, 'plan_id' => $m->savings_plan_id]);

                        return;
                    }

                    $saved = round((float) $plan->saved_amount + $amount, 2);
                    $plan->forceFill(['saved_amount' => $saved])->save();

                    if ($plan->type === 'target' && $saved >= (float) $plan->target_amount) {
                        $plan->forceFill(['status' => 'completed', 'completed_at' => now(), 'auto_debit' => false])->save();
                    }
                    break;
            }

            $m->forceFill([
                'status' => SavingsMovement::COMPLETED,
                'savings_plan_id' => $plan->id,
                'completed_at' => now(),
                'failure_reason' => null,
            ])->save();

            ActivityLogger::log(
                userId: $user->id,
                action: match ($m->operation) {
                    'create_fixed', 'create_flexi' => 'savings_plan_created',
                    'top_up' => 'savings_topup',
                    default => 'savings_contribution_processed',
                },
                description: "₦{$amount} into savings: {$plan->title}",
                request: $request,
                metadata: ['plan_id' => $plan->id, 'movement_id' => $m->id, 'operation' => $m->operation],
            );
        });
    }

    /** IN failed: return the amount to the wallet. */
    public function reverse(SavingsMovement $movement, string $reason, ?Request $request = null): void
    {
        DB::transaction(function () use ($movement, $reason, $request) {
            $user = User::whereKey($movement->user_id)->lockForUpdate()->firstOrFail();
            $m = SavingsMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($m->status !== SavingsMovement::RESERVED || $m->direction !== 'in') {
                return;
            }

            $amount = (float) $m->amount;
            $before = (float) $user->ngn_balance;
            $after = round($before + $amount, 2);
            $user->forceFill(['ngn_balance' => $after])->save();

            $txn = $this->ledger->record($user, 'credit', $amount, $before, $after, Str::limit("Reversed: {$m->narration}", 250, ''), request: $request);

            $m->forceFill([
                'status' => SavingsMovement::REVERSED,
                'failure_reason' => mb_substr($reason, 0, 1000),
                'reversal_transaction_id' => $txn->id,
            ])->save();

            Log::warning('Savings movement reversed', ['movement_id' => $m->id, 'reason' => $reason]);
        });
    }

    /** OUT succeeded: credit the wallet. */
    public function completeOut(SavingsMovement $movement, ?Request $request = null): void
    {
        DB::transaction(function () use ($movement, $request) {
            $user = User::whereKey($movement->user_id)->lockForUpdate()->firstOrFail();
            $m = SavingsMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($m->status !== SavingsMovement::RESERVED || $m->direction !== 'out') {
                return;
            }

            $p = $m->payload ?? [];
            $amount = (float) $m->amount;
            $before = (float) $user->ngn_balance;
            $after = round($before + $amount, 2);
            $user->forceFill(['ngn_balance' => $after])->save();

            $txn = $this->ledger->record($user, 'credit', $amount, $before, $after, $m->narration, fee: (float) ($p['fee'] ?? 0), request: $request);

            $m->forceFill([
                'status' => SavingsMovement::COMPLETED,
                'wallet_transaction_id' => $txn->id,
                'completed_at' => now(),
                'failure_reason' => null,
            ])->save();

            ActivityLogger::log(
                userId: $user->id,
                action: $p['activity'][0] ?? 'savings_withdrawal',
                description: $p['activity'][1] ?? "₦{$amount} from savings to wallet",
                request: $request,
                metadata: ['plan_id' => $m->savings_plan_id, 'movement_id' => $m->id, 'payout' => $amount, 'fee' => $p['fee'] ?? 0],
            );
        });
    }

    /** OUT failed: put the plan back exactly as it was. */
    public function restoreOut(SavingsMovement $movement, string $reason): void
    {
        DB::transaction(function () use ($movement, $reason) {
            User::whereKey($movement->user_id)->lockForUpdate()->firstOrFail();
            $plan = SavingsPlan::whereKey($movement->savings_plan_id)->lockForUpdate()->first();
            $m = SavingsMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($m->status !== SavingsMovement::RESERVED || $m->direction !== 'out') {
                return;
            }

            $r = ($m->payload ?? [])['restore'] ?? [];

            if ($plan) {
                $update = ['saved_amount' => round((float) $plan->saved_amount + (float) ($r['saved_amount'] ?? 0), 2)];

                if ((float) ($r['interest_earned'] ?? 0) > 0) {
                    $update['interest_earned'] = round((float) $plan->interest_earned + (float) $r['interest_earned'], 2);
                }

                // Undo the status change only if this movement made it.
                if (in_array($plan->status, ['withdrawn', 'matured'], true) && $plan->status !== ($r['status'] ?? $plan->status)) {
                    $update['status'] = $r['status'];
                    $update['completed_at'] = $r['completed_at'] ?? null;
                    $update['auto_debit'] = (bool) ($r['auto_debit'] ?? false);
                }

                $plan->forceFill($update)->save();
            }

            $m->forceFill([
                'status' => SavingsMovement::REVERSED,
                'failure_reason' => mb_substr($reason, 0, 1000),
            ])->save();

            Log::warning('Savings withdrawal reversed: plan restored', ['movement_id' => $m->id, 'plan_id' => $m->savings_plan_id, 'reason' => $reason]);
        });
    }

    // ═════════════════════════════════════════════════════════════════════
    // VFD balance pre-checks (before anything is recorded)
    // ═════════════════════════════════════════════════════════════════════

    /** The customer's VFD account must hold the amount being saved. */
    private function precheckCustomer(User $user, float $amount, string $field): void
    {
        if (empty($user->vfd_account_number)) {
            throw ValidationException::withMessages([$field => ['Your account is not ready yet. Please complete identity verification first.']]);
        }

        $enquiry = $this->vfd->accountEnquiry((string) $user->vfd_account_number);

        if (!($enquiry['success'] ?? false)) {
            throw ValidationException::withMessages([$field => ["We couldn't reach the bank to confirm your balance. Please try again in a moment."]]);
        }

        if ((float) $enquiry['account_balance'] + 0.005 < $amount) {
            Log::warning('Savings pre-check: customer VFD balance below the amount', [
                'user_id' => $user->id,
                'amount' => $amount,
                'vfd_balance' => $enquiry['account_balance'],
                'wallet_balance' => $user->ngn_balance,
            ]);

            throw ValidationException::withMessages([$field => ['Insufficient balance in your account.']]);
        }
    }

    /** The corporate account must hold the payout. */
    private function precheckCorporate(float $amount, int $userId): void
    {
        $corporate = (string) config('vfd.corporate_account');
        $enquiry = $corporate !== '' ? $this->vfd->accountEnquiry($corporate) : ['success' => false];

        if (!($enquiry['success'] ?? false)) {
            throw ValidationException::withMessages(['plan' => ["We couldn't reach the bank. Please try again in a moment."]]);
        }

        if ((float) $enquiry['account_balance'] + 0.005 < $amount) {
            Log::critical('Savings pre-check: CORPORATE ACCOUNT BALANCE TOO LOW for a payout', [
                'user_id' => $userId,
                'payout_up_to' => $amount,
                'corporate_balance' => $enquiry['account_balance'],
            ]);

            throw ValidationException::withMessages(['plan' => ['Withdrawals are briefly unavailable. Please try again shortly.']]);
        }
    }

    /** A Target contribution's final amount is capped, so check the capped figure. */
    private function amountToCheck(string $operation, float $amount, ?int $planId): float
    {
        if ($operation !== 'contribution' || !$planId) {
            return $amount;
        }

        $plan = SavingsPlan::find($planId);

        if ($plan && $plan->type === 'target') {
            return max(0, min($amount, round((float) $plan->target_amount - (float) $plan->saved_amount, 2)));
        }

        return $amount;
    }

    // ═════════════════════════════════════════════════════════════════════
    // Internals
    // ═════════════════════════════════════════════════════════════════════

    /**
     * @param callable(SavingsPlan):array $change  what the payout does to the plan
     * @param callable(SavingsPlan):float $maxPayout  upper bound on the payout, for the pre-check
     */
    private function startOut(User $user, int $planId, string $operation, callable $change, callable $maxPayout, ?Request $request = null): SavingsMovement
    {
        return WalletLock::run($user->id, function () use ($user, $planId, $operation, $change, $maxPayout, $request) {
            if (config('vfd.enabled')) {
                $plan = SavingsPlan::findOrFail($planId);

                if ((int) $plan->user_id !== (int) $user->id) {
                    abort(403);
                }

                $this->precheckCorporate((float) $maxPayout($plan), $user->id);
            }

            $movement = $this->reserveOut($user, $planId, $operation, $change);

            if (!config('vfd.enabled')) {
                $this->completeOut($movement, $request);

                return $movement->fresh();
            }

            try {
                $transfer = $this->moves->creditFromPool($user->fresh(), (string) $movement->amount, $movement->reference, self::PURPOSE_OUT, $movement->narration);
            } catch (VfdNotSentException|\InvalidArgumentException $e) {
                $this->restoreOut($movement, 'Not sent to the bank: ' . $e->getMessage());

                return $movement->fresh();
            }

            $this->settle($movement, $transfer, $request);

            return $movement->fresh();
        });
    }

    /** OUT: reduce the plan and record the movement, under row locks. */
    private function reserveOut(User $user, int $planId, string $operation, callable $change): SavingsMovement
    {
        return DB::transaction(function () use ($user, $planId, $operation, $change) {
            $wallet = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $plan = SavingsPlan::whereKey($planId)->lockForUpdate()->firstOrFail();

            if ((int) $plan->user_id !== (int) $wallet->id) {
                abort(403);
            }

            $c = $change($plan);

            $restore = [
                'saved_amount' => $c['removed_saved'],
                'interest_earned' => $c['removed_interest'],
                'status' => $plan->status,
                'completed_at' => $plan->getRawOriginal('completed_at'),
                'auto_debit' => (bool) $plan->auto_debit,
            ];

            $plan->forceFill($c['plan'])->save();

            return SavingsMovement::create([
                'user_id' => $wallet->id,
                'savings_plan_id' => $plan->id,
                'reference' => 'SVOUT-' . Str::upper(Str::random(16)),
                'direction' => 'out',
                'operation' => $operation,
                'amount' => $c['payout'],
                'narration' => mb_substr($c['narration'], 0, 255),
                'payload' => [
                    'fee' => $c['fee'],
                    'restore' => $restore,
                    'message' => $c['message'],
                    'response' => $c['response'],
                    'activity' => $c['activity'],
                ],
                'status' => SavingsMovement::RESERVED,
            ]);
        });
    }

    /** What a withdrawal does to the plan. Same rules as before VFD. */
    private function withdrawalChange(SavingsPlan $plan, ?float $requestedAmount): array
    {
        if (!in_array($plan->status, ['active', 'completed'], true)) {
            throw ValidationException::withMessages(['plan' => ['This plan cannot be withdrawn from.']]);
        }

        // Early Fixed withdrawal: interest forfeited, penalty on the principal.
        if ($plan->type === 'fixed' && $plan->status === 'active') {
            $principal = (float) $plan->saved_amount;
            $penaltyRate = $this->settings->get('fixed_early_withdrawal_penalty_rate', 1.5) / 100;
            $penalty = round($principal * $penaltyRate, 2);
            $payout = round($principal - $penalty, 2);

            if ($payout <= 0) {
                throw ValidationException::withMessages(['plan' => ['This plan has no withdrawable balance after penalty.']]);
            }

            $pct = rtrim(rtrim(number_format($penaltyRate * 100, 2), '0'), '.');

            return [
                'payout' => $payout,
                'fee' => $penalty,
                'narration' => "Early withdrawal from {$plan->title} (interest forfeited, {$pct}% penalty)",
                'plan' => ['saved_amount' => 0, 'status' => 'withdrawn', 'completed_at' => now()],
                'removed_saved' => $principal,
                'removed_interest' => 0,
                'message' => "Plan withdrawn early. Interest was forfeited and a {$pct}% penalty applied.",
                'response' => ['principal' => $principal, 'penalty' => $penalty, 'payout' => $payout],
                'activity' => ['savings_early_withdrawal', "Early Fixed withdrawal: ₦{$payout} paid out (principal ₦{$principal}, penalty ₦{$penalty}), interest forfeited"],
            ];
        }

        $withdrawAmount = $requestedAmount !== null ? round($requestedAmount, 2) : (float) $plan->saved_amount;

        if ($withdrawAmount > (float) $plan->saved_amount) {
            throw ValidationException::withMessages(['amount' => ['Withdrawal amount exceeds available balance.']]);
        }

        if ($withdrawAmount <= 0) {
            throw ValidationException::withMessages(['amount' => ['Nothing available to withdraw.']]);
        }

        $newSaved = round((float) $plan->saved_amount - $withdrawAmount, 2);
        $closing = $newSaved <= 0 ? ['status' => 'withdrawn', 'completed_at' => now(), 'auto_debit' => false] : [];

        // Flexi: interest is withdrawn first, and withholding tax applies to it.
        if ($plan->type === 'flexi') {
            $interestPortion = min((float) $plan->interest_earned, $withdrawAmount);
            $taxRate = $this->settings->get('withholding_tax_rate', 10.0) / 100;
            $tax = $plan->interest_disabled ? 0.0 : round($interestPortion * $taxRate, 2);
            $payout = round($withdrawAmount - $tax, 2);

            if ($payout <= 0) {
                throw ValidationException::withMessages(['amount' => ['This amount is too small to withdraw.']]);
            }

            return [
                'payout' => $payout,
                'fee' => $tax,
                'narration' => "Withdrawal from {$plan->title}" . ($tax > 0 ? " (₦{$tax} withholding tax on interest)" : ''),
                'plan' => [
                    'saved_amount' => $newSaved,
                    'interest_earned' => max(0, round((float) $plan->interest_earned - $interestPortion, 2)),
                ] + $closing,
                'removed_saved' => $withdrawAmount,
                'removed_interest' => $interestPortion,
                'message' => 'Withdrawal successful.',
                'response' => ['withdrawn' => $withdrawAmount, 'tax_withheld' => $tax, 'payout' => $payout],
                'activity' => ['savings_withdrawal', "₦{$withdrawAmount} withdrawn from '{$plan->title}' (₦{$interestPortion} interest, ₦{$tax} tax withheld)"],
            ];
        }

        // Target and completed plans: plain withdrawal.
        return [
            'payout' => $withdrawAmount,
            'fee' => 0,
            'narration' => "Withdrawal from {$plan->title}",
            'plan' => ['saved_amount' => $newSaved] + $closing,
            'removed_saved' => $withdrawAmount,
            'removed_interest' => 0,
            'message' => 'Withdrawal successful.',
            'response' => ['withdrawn' => $withdrawAmount, 'payout' => $withdrawAmount],
            'activity' => ['savings_withdrawal', "₦{$withdrawAmount} withdrawn from '{$plan->title}'"],
        ];
    }

    /** What a (non-renewing) maturity does to the plan. */
    private function maturityChange(SavingsPlan $plan): array
    {
        if ($plan->type !== 'fixed' || $plan->status !== 'active' || $plan->maturity_date?->gt(today())) {
            throw ValidationException::withMessages(['plan' => ['This plan has not matured.']]);
        }

        if ($plan->auto_renew) {
            throw ValidationException::withMessages(['plan' => ['Auto-renewing plans are renewed, not paid out.']]);
        }

        $m = $this->maturityPayout($plan);

        return [
            'payout' => $m['total'],
            'fee' => 0,
            'narration' => "Fixed savings matured: {$plan->title}",
            'plan' => ['status' => 'matured', 'saved_amount' => 0, 'completed_at' => now()],
            'removed_saved' => (float) $plan->saved_amount,
            'removed_interest' => 0,
            'message' => 'Plan matured.',
            'response' => ['principal' => $m['principal'], 'interest' => $m['interest'], 'payout' => $m['total']],
            'activity' => ['fixed_plan_matured', "Fixed plan '{$plan->title}' matured; ₦{$m['total']} credited to wallet"],
        ];
    }

    /** IN: debit the wallet and record the movement, under row locks. */
    private function reserve(User $user, string $operation, float $amount, array $payload, ?int $planId, string $narration, ?Request $request, string $field): SavingsMovement
    {
        return DB::transaction(function () use ($user, $operation, $amount, $payload, $planId, $narration, $request, $field) {
            $wallet = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($planId) {
                $plan = SavingsPlan::whereKey($planId)->lockForUpdate()->firstOrFail();
                $amount = $this->checkPlan($plan, $wallet, $operation, $amount);
            }

            if ($amount <= 0) {
                throw ValidationException::withMessages([$field => ['Nothing to add to this plan.']]);
            }

            // Tier 0 refused; daily limit checked on the locked row, like transfers.
            $this->limits->assertWithinLimit($wallet, $amount, $field);

            if ((float) $wallet->ngn_balance < $amount) {
                throw ValidationException::withMessages([$field => ['Insufficient wallet balance.']]);
            }

            $before = (float) $wallet->ngn_balance;
            $after = round($before - $amount, 2);
            $wallet->forceFill(['ngn_balance' => $after])->save();

            $txn = $this->ledger->record($wallet, 'debit', $amount, $before, $after, $narration, request: $request);

            return SavingsMovement::create([
                'user_id' => $wallet->id,
                'savings_plan_id' => $planId,
                'reference' => 'SVIN-' . Str::upper(Str::random(16)),
                'direction' => 'in',
                'operation' => $operation,
                'amount' => $amount,
                'narration' => mb_substr($narration, 0, 255),
                'payload' => $payload ?: null,
                'status' => SavingsMovement::RESERVED,
                'wallet_transaction_id' => $txn->id,
            ]);
        });
    }

    /** Re-checks an existing plan under its row lock. Returns the amount to move. */
    private function checkPlan(SavingsPlan $plan, User $wallet, string $operation, float $amount): float
    {
        if ((int) $plan->user_id !== (int) $wallet->id) {
            abort(403);
        }

        if ($plan->status !== 'active') {
            throw ValidationException::withMessages(['plan' => ['This plan cannot be topped up.']]);
        }

        if ($plan->type === 'fixed') {
            throw ValidationException::withMessages([
                'plan' => ['Fixed savings plans cannot be topped up. Consider creating a new plan instead.'],
            ]);
        }

        if ($operation === 'contribution') {
            if (!$plan->auto_debit || $plan->next_contribution_date?->gt(today())) {
                throw ValidationException::withMessages(['plan' => ['This contribution is not due.']]);
            }

            if ($plan->type === 'target') {
                $amount = min($amount, round((float) $plan->target_amount - (float) $plan->saved_amount, 2));
            }
        }

        return round($amount, 2);
    }
}
