<?php

namespace App\Console\Commands;

use App\Models\SavingsPlan;
use App\Models\Transaction;
use App\Models\TransactionCategory;
use App\Services\ActivityLogger;
use App\Services\TransactionHashService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProcessTargetContributions extends Command
{
    protected $signature = 'savings:process-target-contributions';
    protected $description = 'Debit due contributions for active Target savings plans and credit them to the plan.';

    public function handle(): int
    {
        $duePlans = SavingsPlan::where('type', 'target')
            ->where('status', 'active')
            ->where('auto_debit', true)
            ->whereDate('next_contribution_date', '<=', now()->toDateString())
            ->whereColumn('saved_amount', '<', 'target_amount')
            ->get();

        $this->info("Found {$duePlans->count()} target plan(s) due for contribution.");

        foreach ($duePlans as $plan) {
            $this->processSinglePlan($plan);
        }

        return self::SUCCESS;
    }

    private function processSinglePlan(SavingsPlan $plan): void
    {
        $user = $plan->user;

        // Cap the contribution at what's actually left to reach the target,
        // so the final cycle doesn't overshoot.
        $remaining = $plan->target_amount - $plan->saved_amount;
        $amount = min((float) $plan->contribution_amount, (float) $remaining);

        if ($amount <= 0) {
            return;
        }

        if ($user->ngn_balance < $amount) {
            Log::info("Skipped Target contribution for plan {$plan->id}: insufficient balance.");
            ActivityLogger::log(
                userId: $user->id,
                action: 'target_contribution_skipped',
                description: "Insufficient balance for Target plan '{$plan->title}' contribution of ₦{$amount}",
                metadata: ['plan_id' => $plan->id],
            );
            $this->advanceNextContributionDate($plan);
            return;
        }

        DB::transaction(function () use ($plan, $user, $amount) {
            $balanceBefore = $user->ngn_balance;
            $balanceAfter = $balanceBefore - $amount;

            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $newSavedAmount = $plan->saved_amount + $amount;
            $plan->forceFill(['saved_amount' => $newSavedAmount])->save();

            $category = TransactionCategory::where('slug', 'savings')->first();
            $txn = Transaction::create([
                'reference' => 'SAV-' . Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'transaction_category_id' => $category?->id,
                'type' => 'debit',
                'channel' => 'app',
                'currency' => 'NGN',
                'amount' => $amount,
                'fee' => 0,
                'total_amount' => $amount,
                'ngn_balance_before' => $balanceBefore,
                'ngn_balance_after' => $balanceAfter,
                'usd_balance_before' => $user->usd_balance,
                'usd_balance_after' => $user->usd_balance,
                'status' => 'successful',
                'initiated_at' => now(),
                'completed_at' => now(),
                'provider' => 'internal_wallet_transfer',
                'narration' => "Target savings contribution: {$plan->title}",
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            $this->advanceNextContributionDate($plan);

            // Target reached — mark completed, funds stay in the plan
            // (a separate withdrawal endpoint releases them back to wallet).
            if ($newSavedAmount >= $plan->target_amount) {
                $plan->forceFill([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'auto_debit' => false,
                ])->save();
            }

            ActivityLogger::log(
                userId: $user->id,
                action: 'target_contribution_processed',
                description: "₦{$amount} contributed to Target plan '{$plan->title}'",
                metadata: ['plan_id' => $plan->id, 'amount' => $amount, 'new_saved_amount' => $newSavedAmount],
            );
        });
    }

    private function advanceNextContributionDate(SavingsPlan $plan): void
    {
        $next = match ($plan->frequency) {
            'daily' => now()->addDay(),
            'weekly' => now()->addWeek(),
            'monthly' => now()->addMonth(),
            default => now()->addDay(),
        };

        $plan->forceFill(['next_contribution_date' => $next->toDateString()])->save();
    }

    
}