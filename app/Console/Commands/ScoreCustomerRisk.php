<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\CustomerRiskScoringService;
use App\Services\TransactionMonitoringService;
use Illuminate\Console\Command;

class ScoreCustomerRisk extends Command
{
    protected $signature = 'aml:score-customers {--user= : Score only this user ID}';
    protected $description = 'Recalculates the AML risk rating of every customer (or one, with --user).';

    public function handle(CustomerRiskScoringService $scoring, TransactionMonitoringService $monitoring): int
    {
        $alerts = collect();
        $counts = ['low' => 0, 'medium' => 0, 'high' => 0];

        $query = User::query();

        if ($userId = $this->option('user')) {
            $query->whereKey($userId);
        }

        $query->chunkById(200, function ($users) use ($scoring, &$alerts, &$counts) {
            foreach ($users as $user) {
                try {
                    if ($alert = $scoring->assess($user)) {
                        $alerts->push($alert);
                    }
                    $counts[$user->risk_level]++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });

        $monitoring->notify($alerts);

        $this->info(sprintf(
            'Risk scoring: %d low, %d medium, %d high. %d new high-risk alert(s).',
            $counts['low'], $counts['medium'], $counts['high'], $alerts->count(),
        ));

        return self::SUCCESS;
    }
}