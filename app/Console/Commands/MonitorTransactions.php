<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\CustomerRiskScoringService;
use App\Services\TransactionMonitoringService;
use Illuminate\Console\Command;

class MonitorTransactions extends Command
{
    protected $signature = 'aml:monitor';
    protected $description = 'Checks recent customer transactions against AML monitoring rules and raises alerts.';

    public function handle(TransactionMonitoringService $monitoring, CustomerRiskScoringService $scoring): int
    {
        $created = collect();
        $checked = 0;

        User::whereHas('transactions', fn ($q) => $q->where('created_at', '>=', now()->subDay()))
            ->chunkById(100, function ($users) use ($monitoring, $scoring, &$created, &$checked) {
                foreach ($users as $user) {
                    $checked++;
                    $new = $monitoring->evaluate($user);

                    // A new alert changes the customer's risk, so rescore now
                    // rather than waiting for the hourly run.
                    if ($new->isNotEmpty()) {
                        try {
                            if ($riskAlert = $scoring->assess($user)) {
                                $new->push($riskAlert);
                            }
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }

                    $created = $created->merge($new);
                }
            });

        // notify() loads each alert's user itself and does nothing when empty.
        $monitoring->notify($created);

        $this->info("AML monitoring: {$checked} customer(s) checked, {$created->count()} new alert(s).");

        return self::SUCCESS;
    }
}