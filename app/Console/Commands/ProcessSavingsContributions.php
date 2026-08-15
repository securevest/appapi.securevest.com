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

class ProcessSavingsContributions extends Command
{
    
    protected $signature = 'savings:process-contributions';
    protected $description = 'Debit due recurring contributions for Target and Flexi (AutoSave) plans.';

    public function handle(): int
    {
        $currentHour = now()->hour;

        $query = SavingsPlan::whereIn('type', ['target', 'flexi'])
            ->where('status', 'active')
            ->where('auto_debit', true)
            ->whereDate('next_contribution_date', '<=', now()->toDateString())
            ->where(function ($q) {
                $q->where('type', 'flexi')
                    ->orWhereColumn('saved_amount', '<', 'target_amount');
            });

        if ($currentHour === 1) {
            // The default hourly slot: pick up every plan that isn't using
            // custom timing, plus any custom-time plan whose chosen hour is
            // also 1 (avoids double-processing those in two branches).
            $query->where(function ($q) use ($currentHour) {
                $q->where('custom_deduction_time', false)
                    ->orWhere(function ($q2) use ($currentHour) {
                        $q2->where('custom_deduction_time', true)
                            ->whereRaw('HOUR(deduction_time) = ?', [$currentHour]);
                    });
            });
        } else {
            // Every other hour: only plans with a custom time matching
            // this specific hour are due.
            $query->where('custom_deduction_time', true)
                ->whereRaw('HOUR(deduction_time) = ?', [$currentHour]);
        }

        $duePlans = $query->get();

        $this->info("Found {$duePlans->count()} plan(s) due for contribution this hour.");

        foreach ($duePlans as $plan) {
            $this->processSinglePlan($plan);
        }

        return self::SUCCESS;
    }

    private function processSinglePlan(SavingsPlan $plan): void
    {
        $user = $plan->user;

        $amount = (float) $plan->contribution_amount;

        // Target plans cap the final contribution at what's left to reach
        // the goal. Flexi has no cap — full amount every cycle.
        if ($plan->type === 'target') {
            $remaining = $plan->target_amount - $plan->saved_amount;
            $amount = min($amount, (float) $remaining);
        }

        if ($amount <= 0) {
            return;
        }

        if ($user->ngn_balance < $amount) {
            Log::info("Skipped contribution for plan {$plan->id} ({$plan->type}): insufficient balance.");
            ActivityLogger::log(
                userId: $user->id,
                action: 'savings_contribution_skipped',
                description: "Insufficient balance for '{$plan->title}' contribution of ₦{$amount}",
                metadata: ['plan_id' => $plan->id, 'type' => $plan->type],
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
                'narration' => ($plan->type === 'target' ? 'Target' : 'Flexi AutoSave') . " contribution: {$plan->title}",
            ]);

            app(TransactionHashService::class)->chainAndSave($txn);

            $this->advanceNextContributionDate($plan);

            if ($plan->type === 'target' && $newSavedAmount >= $plan->target_amount) {
                $plan->forceFill([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'auto_debit' => false,
                ])->save();
            }

            ActivityLogger::log(
                userId: $user->id,
                action: 'savings_contribution_processed',
                description: "₦{$amount} contributed to '{$plan->title}' ({$plan->type})",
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