<?php

namespace App\Console\Commands;

use App\Models\SavingsPlan;
use Illuminate\Console\Command;

class AccrueFlexiInterest extends Command
{
    protected $signature = 'savings:accrue-flexi-interest';
    protected $description = 'Accrue one day of interest on active Flexi savings plans with a positive balance.';

    public function handle(): int
    {
        $plans = SavingsPlan::where('type', 'flexi')
            ->where('status', 'active')
            ->where('interest_disabled', false)
            ->where('saved_amount', '>', 0)
            ->get();

        $this->info("Accruing interest on {$plans->count()} Flexi plan(s).");

        foreach ($plans as $plan) {
            $dailyInterest = (float) $plan->saved_amount * ((float) $plan->interest_rate / 100) / 365;

            $plan->forceFill([
                'saved_amount' => $plan->saved_amount + $dailyInterest,
                'interest_earned' => $plan->interest_earned + $dailyInterest,
            ])->save();
        }

        return self::SUCCESS;
    }
}