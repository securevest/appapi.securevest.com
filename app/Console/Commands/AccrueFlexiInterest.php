<?php

namespace App\Console\Commands;

use App\Models\SavingsPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AccrueFlexiInterest extends Command
{
    protected $signature = 'savings:accrue-flexi-interest {--force : Run even if interest was already accrued today}';
    protected $description = 'Accrue one day of interest on active Flexi savings plans with a positive balance.';

    public function handle(): int
    {
        // Interest is daily: a second run on the same day would pay it twice.
        $runKey = 'savings:flexi-interest-accrued:' . now()->toDateString();

        if (!$this->option('force') && !Cache::add($runKey, now()->toIso8601String(), now()->addDays(2))) {
            $this->warn('Flexi interest has already been accrued today. Use --force to run again.');
            return self::SUCCESS;
        }

        $accrued = 0;
        $total = 0.0;

        SavingsPlan::where('type', 'flexi')
            ->where('status', 'active')
            ->where('interest_disabled', false)
            ->where('saved_amount', '>', 0)
            ->select('id')
            ->chunkById(500, function ($plans) use (&$accrued, &$total) {
                foreach ($plans as $row) {
                    try {
                        $interest = $this->accrueOne($row->id);
                        if ($interest > 0) {
                            $accrued++;
                            $total += $interest;
                        }
                    } catch (\Throwable $e) {
                        report($e);
                        $this->error("Plan {$row->id} failed: {$e->getMessage()}");
                    }
                }
            });

        $this->info(sprintf('Accrued interest on %d Flexi plan(s), ₦%s in total.', $accrued, number_format($total, 2)));

        return self::SUCCESS;
    }

    /**
     * Locks the plan so a withdrawal or top-up running at the same moment
     * can't be overwritten by this update (or the reverse).
     */
    private function accrueOne(int $planId): float
    {
        return DB::transaction(function () use ($planId) {
            $plan = SavingsPlan::whereKey($planId)->lockForUpdate()->first();

            if (!$plan
                || $plan->status !== 'active'
                || $plan->interest_disabled
                || (float) $plan->saved_amount <= 0) {
                return 0.0;
            }

            $dailyInterest = round((float) $plan->saved_amount * ((float) $plan->interest_rate / 100) / 365, 2);

            if ($dailyInterest <= 0) {
                return 0.0;
            }

            $plan->forceFill([
                'saved_amount' => round((float) $plan->saved_amount + $dailyInterest, 2),
                'interest_earned' => round((float) $plan->interest_earned + $dailyInterest, 2),
            ])->save();

            return $dailyInterest;
        });
    }
}