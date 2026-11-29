<?php

namespace App\Console\Commands;

use App\Models\SavingsPlan;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\SavingsLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessSavingsContributions extends Command
{
    protected $signature = 'savings:process-contributions';
    protected $description = 'Debit due recurring contributions for Target and Flexi (AutoSave) plans.';

    public function handle(SavingsLedger $ledger): int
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
            // The default slot: every plan not using custom timing, plus
            // custom-time plans whose chosen hour is also 1.
            $query->where(function ($q) use ($currentHour) {
                $q->where('custom_deduction_time', false)
                    ->orWhere(function ($q2) use ($currentHour) {
                        $q2->where('custom_deduction_time', true)
                            ->whereRaw('HOUR(deduction_time) = ?', [$currentHour]);
                    });
            });
        } else {
            // Every other hour: only custom-time plans due at this hour.
            $query->where('custom_deduction_time', true)
                ->whereRaw('HOUR(deduction_time) = ?', [$currentHour]);
        }

        $planIds = $query->pluck('id');

        $this->info("Found {$planIds->count()} plan(s) due for contribution this hour.");

        foreach ($planIds as $planId) {
            try {
                $this->processSinglePlan($planId, $ledger);
            } catch (\Throwable $e) {
                report($e);
                $this->error("Plan {$planId} failed: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function processSinglePlan(int $planId, SavingsLedger $ledger): void
    {
        DB::transaction(function () use ($planId, $ledger) {
            // Lock order: user, then plan (same as the app).
            $userId = SavingsPlan::whereKey($planId)->value('user_id');
            $user = User::whereKey($userId)->lockForUpdate()->first();
            $plan = SavingsPlan::whereKey($planId)->lockForUpdate()->first();

            // Re-check after locking: the customer may have withdrawn, completed
            // or paused the plan since it was selected, or it already ran.
            if (!$user || !$plan
                || $plan->status !== 'active'
                || !$plan->auto_debit
                || $plan->next_contribution_date?->gt(today())) {
                return;
            }

            $amount = (float) $plan->contribution_amount;

            // Target plans cap the final contribution at what is left to reach
            // the goal. Flexi has no cap.
            if ($plan->type === 'target') {
                $amount = min($amount, round((float) $plan->target_amount - (float) $plan->saved_amount, 2));
            }

            $amount = round($amount, 2);

            if ($amount <= 0) {
                return;
            }

            if ((float) $user->ngn_balance < $amount) {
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

            $balanceBefore = (float) $user->ngn_balance;
            $balanceAfter = round($balanceBefore - $amount, 2);
            $user->forceFill(['ngn_balance' => $balanceAfter])->save();

            $newSavedAmount = round((float) $plan->saved_amount + $amount, 2);
            $plan->forceFill(['saved_amount' => $newSavedAmount])->save();

            $ledger->record(
                $user, 'debit', $amount, $balanceBefore, $balanceAfter,
                ($plan->type === 'target' ? 'Target' : 'Flexi AutoSave') . " contribution: {$plan->title}",
            );

            $this->advanceNextContributionDate($plan);

            if ($plan->type === 'target' && $newSavedAmount >= (float) $plan->target_amount) {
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