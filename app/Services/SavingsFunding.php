<?php

namespace App\Services;

use App\Exceptions\VfdNotSentException;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\User;
use App\Models\VfdTransfer;
use App\Services\Vfd\VfdMoveService;
use App\Support\WalletLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Money INTO savings: wallet -> plan, with the real naira moving from the
 * customer's VFD account to the SecureVest corporate account.
 *
 *   1. WalletLock for the customer (one money operation at a time).
 *   2. Reserve: debit the wallet + ledger entry + savings_movements row.
 *   3. VFD debitToPool (skipped when VFD_ENABLED=false).
 *   4. Successful -> credit/create the plan. Failed -> return the amount to
 *      the wallet. Pending -> finished later by the settlement job, through
 *      the CompleteSavingsMovement listener.
 *
 * complete() and reverse() lock the rows and run only from 'reserved', so a
 * movement is finished exactly once however many times they're called.
 */
class SavingsFunding
{
    public const PURPOSE_IN = 'savings_deposit';

    public const OPERATIONS = ['create_fixed', 'create_flexi', 'top_up', 'contribution'];

    public function __construct(
        private SavingsLedger $ledger,
        private VfdMoveService $moves,
    ) {}

    /**
     * @param string $field  validation field name for error messages
     * @throws ValidationException  insufficient balance, or the plan can't take money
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
            $movement = $this->reserve($user, $operation, $amount, $payload, $planId, $narration, $request, $field);

            if (!config('vfd.enabled')) {
                // Book-only mode (local, and production until VFD is switched on).
                $this->complete($movement, $request);

                return $movement->fresh();
            }

            try {
                $transfer = $this->moves->debitToPool(
                    $user->fresh(),
                    (string) $movement->amount,
                    $movement->reference,
                    self::PURPOSE_IN,
                    $narration,
                );
            } catch (VfdNotSentException|\InvalidArgumentException $e) {
                $this->reverse($movement, 'Not sent to the bank: ' . $e->getMessage(), $request);

                return $movement->fresh();
            }

            $this->settle($movement, $transfer, $request);

            return $movement->fresh();
        });
    }

    /** Applies a VFD outcome. Safe to call repeatedly. */
    public function settle(SavingsMovement $movement, VfdTransfer $transfer, ?Request $request = null): void
    {
        if ($transfer->isSuccessful()) {
            $this->complete($movement, $request);
        } elseif ($transfer->isFailed()) {
            $this->reverse($movement, $transfer->failure_reason ?: 'The bank did not move the money.', $request);
        }
        // Pending: the settlement job finishes it.
    }

    /** Money reached savings: create or credit the plan. */
    public function complete(SavingsMovement $movement, ?Request $request = null): void
    {
        DB::transaction(function () use ($movement, $request) {
            // Lock order: user, then plan, then movement.
            $user = User::whereKey($movement->user_id)->lockForUpdate()->firstOrFail();
            $plan = $movement->savings_plan_id
                ? SavingsPlan::whereKey($movement->savings_plan_id)->lockForUpdate()->first()
                : null;
            $m = SavingsMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($m->status !== SavingsMovement::RESERVED) {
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

    /** The money didn't move: return it to the wallet. */
    public function reverse(SavingsMovement $movement, string $reason, ?Request $request = null): void
    {
        DB::transaction(function () use ($movement, $reason, $request) {
            $user = User::whereKey($movement->user_id)->lockForUpdate()->firstOrFail();
            $m = SavingsMovement::whereKey($movement->id)->lockForUpdate()->firstOrFail();

            if ($m->status !== SavingsMovement::RESERVED) {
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

    /** Step 2: debit the wallet and record the movement, under row locks. */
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

        // Fixed plans are a locked lump sum for a fixed tenure.
        if ($plan->type === 'fixed') {
            throw ValidationException::withMessages([
                'plan' => ['Fixed savings plans cannot be topped up. Consider creating a new plan instead.'],
            ]);
        }

        if ($operation === 'contribution') {
            if (!$plan->auto_debit || $plan->next_contribution_date?->gt(today())) {
                throw ValidationException::withMessages(['plan' => ['This contribution is not due.']]);
            }

            // A Target plan's last contribution is capped at what's left to reach the goal.
            if ($plan->type === 'target') {
                $amount = min($amount, round((float) $plan->target_amount - (float) $plan->saved_amount, 2));
            }
        }

        return round($amount, 2);
    }
}