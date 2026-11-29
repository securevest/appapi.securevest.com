<?php

namespace App\Console\Commands;

use App\Exceptions\WalletBusyException;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\SavingsFunding;
use App\Services\SavingsLedger;
use App\Support\WalletLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Matured Fixed plans:
 *   - auto-renew: payout and renewal are booked in the wallet ledger; no money
 *     moves at VFD (it stays in the corporate account).
 *   - no auto-renew: paid out through SavingsFunding (corporate account ->
 *     customer's VFD account -> wallet). If VFD can't pay, the plan stays
 *     active and is retried on the next run.
 * Both run under the customer's WalletLock.
 */
class ProcessMaturedFixedPlans extends Command
{
    protected $signature = 'savings:process-matured-fixed-plans';
    protected $description = 'Pay out (or renew) Fixed savings plans that have reached maturity.';

    public function handle(SavingsFunding $funding, SavingsLedger $ledger): int
    {
        $planIds = SavingsPlan::where('type', 'fixed')
            ->where('status', 'active')
            ->whereDate('maturity_date', '<=', now()->toDateString())
            ->pluck('id');

        $this->info("Found {$planIds->count()} matured Fixed plan(s).");

        foreach ($planIds as $planId) {
            try {
                $this->processSinglePlan($planId, $funding, $ledger);
            } catch (WalletBusyException $e) {
                $this->warn("Plan {$planId}: wallet busy, will retry on the next run.");
            } catch (ValidationException $e) {
                // Not matured any more (already processed) or changed since selection.
            } catch (\Throwable $e) {
                // One failing plan must not stop the others.
                report($e);
                $this->error("Plan {$planId} failed: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function processSinglePlan(int $planId, SavingsFunding $funding, SavingsLedger $ledger): void
    {
        $plan = SavingsPlan::find($planId);
        $user = $plan ? User::find($plan->user_id) : null;

        if (!$plan || !$user) {
            return;
        }

        if ($plan->auto_renew) {
            WalletLock::run($user->id, fn () => $this->renew($planId, $funding, $ledger));

            return;
        }

        $movement = $funding->mature($user, $planId);

        $this->line("Plan {$planId}: payout " . match ($movement->status) {
            SavingsMovement::COMPLETED => 'credited',
            SavingsMovement::REVERSED => 'not sent; plan restored, will retry',
            default => 'processing at the bank',
        });
    }

    /** Auto-renew: book the payout and the new cycle. No money moves at VFD. */
    private function renew(int $planId, SavingsFunding $funding, SavingsLedger $ledger): void
    {
        DB::transaction(function () use ($planId, $funding, $ledger) {
            // Lock order: user, then plan (same as the app).
            $userId = SavingsPlan::whereKey($planId)->value('user_id');
            $user = User::whereKey($userId)->lockForUpdate()->first();
            $plan = SavingsPlan::whereKey($planId)->lockForUpdate()->first();

            if (!$user || !$plan || $plan->status !== 'active' || !$plan->auto_renew || $plan->maturity_date?->gt(today())) {
                return;
            }

            $m = $funding->maturityPayout($plan);
            $totalPayout = $m['total'];
            $tenureDays = (int) $plan->tenure_days;

            // 1. Pay principal + interest into the wallet.
            $balanceBefore = (float) $user->ngn_balance;
            $balanceAfterPayout = round($balanceBefore + $totalPayout, 2);
            $user->forceFill(['ngn_balance' => $balanceAfterPayout])->save();

            $ledger->record($user, 'credit', $totalPayout, $balanceBefore, $balanceAfterPayout, "Fixed savings matured: {$plan->title}");

            // 2. Move it straight back into a new cycle, with its own debit entry
            //    so the wallet balance and the ledger stay equal.
            $balanceAfterRenewal = round($balanceAfterPayout - $totalPayout, 2);
            $user->forceFill(['ngn_balance' => $balanceAfterRenewal])->save();

            $ledger->record($user, 'debit', $totalPayout, $balanceAfterPayout, $balanceAfterRenewal, "Fixed savings renewed: {$plan->title}");

            $plan->forceFill([
                'principal_amount' => $totalPayout,
                'saved_amount' => $totalPayout,
                'start_date' => now()->toDateString(),
                'maturity_date' => now()->addDays($tenureDays)->toDateString(),
            ])->save();

            ActivityLogger::log(
                userId: $user->id,
                action: 'fixed_plan_renewed',
                description: "Fixed plan '{$plan->title}' matured and auto-renewed with ₦{$totalPayout}",
                metadata: ['plan_id' => $plan->id, 'new_principal' => $totalPayout, 'interest' => $m['interest']],
            );
        });
    }
}