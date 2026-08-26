<?php

namespace App\Console\Commands;

use App\Models\SavingsPlan;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Services\ActivityLogger;
use App\Services\SavingsSettingsService;
use App\Services\TransactionHashService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProcessMaturedFixedPlans extends Command
{
    
    protected $signature = 'savings:process-matured-fixed-plans';
    protected $description = 'Credit principal + interest back to wallet for Fixed savings plans that have reached maturity.';

    public function handle(SavingsSettingsService $settings): int
    {
        $maturedPlans = SavingsPlan::where('type', 'fixed')
            ->where('status', 'active')
            ->whereDate('maturity_date', '<=', now()->toDateString())
            ->get();

        $this->info("Found {$maturedPlans->count()} matured Fixed plan(s).");

        foreach ($maturedPlans as $plan) {
            $this->processSinglePlan($plan, $settings);
        }

        return self::SUCCESS;
    }

    private function processSinglePlan(SavingsPlan $plan, SavingsSettingsService $settings): void
    {
        $principal = (float) $plan->principal_amount;
        $rate = $plan->interest_disabled ? 0.0 : (float) $plan->interest_rate;
        $tenureDays = (int) $plan->tenure_days;

        $taxRate = $settings->get('withholding_tax_rate', 10.0) / 100;

        $interestBeforeTax = $principal * ($rate / 100) * ($tenureDays / 365);
        $withholdingTax = $plan->interest_disabled ? 0.0 : $interestBeforeTax * $taxRate;
        $interestAfterTax = $interestBeforeTax - $withholdingTax;
        $totalPayout = $principal + $interestAfterTax;

        DB::transaction(function () use ($plan, $totalPayout, $interestAfterTax, $tenureDays) {
            $user = $plan->user;
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore + $totalPayout;

            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $category = TransactionCategory::where('slug', 'savings')->first();
            $txn = Transaction::create([
                'reference' => 'SAV-' . Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $category?->id,
                'type' => 'credit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $totalPayout,
                'fee' => 0,
                'total_amount' => $totalPayout,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Fixed savings matured: {$plan->title}",
            ]);

            app(\App\Services\TransactionHashService::class)->chainAndSave($txn);

            if ($plan->auto_renew) {
                // Roll into a fresh cycle at the same tenure/principal,
                // re-debiting the payout as the new principal.
                $balanceAfterRenewal = $balanceAfter - $totalPayout;
                $user->forceFill(['ngn_balance' => $balanceAfterRenewal])->save();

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
                    metadata: ['plan_id' => $plan->id, 'new_principal' => $totalPayout],
                );
            } else {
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
            }
        });
    }
}