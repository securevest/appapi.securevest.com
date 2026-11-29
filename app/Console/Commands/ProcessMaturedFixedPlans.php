<?php

namespace App\Console\Commands;

use App\Models\SavingsPlan;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\SavingsLedger;
use App\Services\SavingsSettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ProcessMaturedFixedPlans extends Command
{
    protected $signature = 'savings:process-matured-fixed-plans';
    protected $description = 'Credit principal + interest back to wallet for Fixed savings plans that have reached maturity.';

    public function handle(SavingsSettingsService $settings, SavingsLedger $ledger): int
    {
        $planIds = SavingsPlan::where('type', 'fixed')
            ->where('status', 'active')
            ->whereDate('maturity_date', '<=', now()->toDateString())
            ->pluck('id');

        $this->info("Found {$planIds->count()} matured Fixed plan(s).");

        foreach ($planIds as $planId) {
            try {
                $this->processSinglePlan($planId, $settings, $ledger);
            } catch (\Throwable $e) {
                // One failing plan must not stop the others.
                report($e);
                $this->error("Plan {$planId} failed: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function processSinglePlan(int $planId, SavingsSettingsService $settings, SavingsLedger $ledger): void
    {
        DB::transaction(function () use ($planId, $settings, $ledger) {
            // Lock order: user, then plan (same as the app).
            $userId = SavingsPlan::whereKey($planId)->value('user_id');
            $user = User::whereKey($userId)->lockForUpdate()->first();
            $plan = SavingsPlan::whereKey($planId)->lockForUpdate()->first();

            // Re-check after locking: another run may have processed it already.
            if (!$user || !$plan || $plan->status !== 'active' || $plan->maturity_date?->gt(today())) {
                return;
            }

            $principal = (float) $plan->principal_amount;
            $rate = $plan->interest_disabled ? 0.0 : (float) $plan->interest_rate;
            $tenureDays = (int) $plan->tenure_days;
            $taxRate = $settings->get('withholding_tax_rate', 10.0) / 100;

            $interestBeforeTax = $principal * ($rate / 100) * ($tenureDays / 365);
            $withholdingTax = $plan->interest_disabled ? 0.0 : $interestBeforeTax * $taxRate;
            $interestAfterTax = round($interestBeforeTax - $withholdingTax, 2);
            $totalPayout = round($principal + $interestAfterTax, 2);

            // 1. Pay principal + interest into the wallet.
            $balanceBefore = (float) $user->ngn_balance;
            $balanceAfterPayout = round($balanceBefore + $totalPayout, 2);
            $user->forceFill(['ngn_balance' => $balanceAfterPayout])->save();

            $ledger->record($user, 'credit', $totalPayout, $balanceBefore, $balanceAfterPayout, "Fixed savings matured: {$plan->title}");

            if ($plan->auto_renew) {
                // 2. Move the payout back into a new cycle, with its own debit
                //    entry so the wallet balance and the ledger stay equal.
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
                    metadata: ['plan_id' => $plan->id, 'new_principal' => $totalPayout, 'interest' => $interestAfterTax],
                );

                return;
            }

            $plan->forceFill([
                'status' => 'matured',
                'saved_amount' => 0,
                'completed_at' => now(),
            ])->save();

            ActivityLogger::log(
                userId: $user->id,
                action: 'fixed_plan_matured',
                description: "Fixed plan '{$plan->title}' matured; ₦{$totalPayout} credited to wallet",
                metadata: ['plan_id' => $plan->id, 'total_payout' => $totalPayout, 'interest' => $interestAfterTax],
            );
        });
    }
}