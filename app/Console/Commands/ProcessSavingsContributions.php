<?php

namespace App\Console\Commands;

use App\Exceptions\WalletBusyException;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\SavingsFunding;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Debits due recurring contributions for Target and Flexi (AutoSave) plans
 * through SavingsFunding: WalletLock, wallet reserved, VFD moves the money to
 * the corporate account, then the plan is credited.
 *
 * The next contribution date moves forward once a contribution has been
 * attempted (completed, processing, or reversed by the bank), or when the
 * wallet is short, or when it would go over the customer's daily limit
 * (skipped for that day). A busy wallet is skipped and picked up on a later run.
 */
class ProcessSavingsContributions extends Command
{
    protected $signature = 'savings:process-contributions';
    protected $description = 'Debit due recurring contributions for Target and Flexi (AutoSave) plans.';

    public function handle(SavingsFunding $funding): int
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
                $this->processSinglePlan($planId, $funding);
            } catch (\Throwable $e) {
                report($e);
                $this->error("Plan {$planId} failed: {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function processSinglePlan(int $planId, SavingsFunding $funding): void
    {
        $plan = SavingsPlan::find($planId);
        $user = $plan ? User::find($plan->user_id) : null;

        if (!$plan || !$user) {
            return;
        }

        $amount = round((float) $plan->contribution_amount, 2);

        if ($amount <= 0) {
            return;
        }

        $label = ($plan->type === 'target' ? 'Target' : 'Flexi AutoSave') . " contribution: {$plan->title}";

        try {
            // SavingsFunding re-checks the plan under lock (still active, still
            // due, Target cap) and the wallet balance.
            $movement = $funding->start($user, 'contribution', $amount, [], $plan->id, $label);
        } catch (WalletBusyException $e) {
            Log::info("Contribution for plan {$plan->id} skipped: wallet busy. Will retry on a later run.");
            return;
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?? '';

            $why = match (true) {
                str_contains($message, 'Insufficient') => 'insufficient balance',
                str_contains($message, 'daily transaction limit') => 'over the daily limit',
                str_contains($message, 'verify your identity') => 'identity not verified',
                default => null,
            };

            if ($why !== null) {
                Log::info("Skipped contribution for plan {$plan->id} ({$plan->type}): {$why}.");

                ActivityLogger::log(
                    userId: $user->id,
                    action: 'savings_contribution_skipped',
                    description: "'{$plan->title}' contribution of ₦{$amount} skipped: {$why}",
                    metadata: ['plan_id' => $plan->id, 'type' => $plan->type, 'reason' => $why],
                );

                $this->advanceNextContributionDate($plan->id);
            }

            // Not due, no longer active, or nothing left to save: nothing to do.
            return;
        }

        $this->advanceNextContributionDate($plan->id);

        if ($movement->status === SavingsMovement::REVERSED) {
            ActivityLogger::log(
                userId: $user->id,
                action: 'savings_contribution_failed',
                description: "The bank didn't move the '{$plan->title}' contribution of ₦{$amount}; the amount was returned to the wallet",
                metadata: ['plan_id' => $plan->id, 'movement_id' => $movement->id],
            );
        }
    }

    private function advanceNextContributionDate(int $planId): void
    {
        DB::transaction(function () use ($planId) {
            $plan = SavingsPlan::whereKey($planId)->lockForUpdate()->first();

            if (!$plan) {
                return;
            }

            $next = match ($plan->frequency) {
                'daily' => now()->addDay(),
                'weekly' => now()->addWeek(),
                'monthly' => now()->addMonth(),
                default => now()->addDay(),
            };

            $plan->forceFill(['next_contribution_date' => $next->toDateString()])->save();
        });
    }
}
