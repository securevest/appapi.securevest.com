<?php

namespace App\Console\Commands;

use App\Models\ReconciliationRun;
use App\Services\ReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Scheduled wallet-versus-VFD checks, run directly on the worker.
 *
 *   reconcile:vfd            every customer (nightly)
 *   reconcile:vfd --active   customers active recently (every 30 minutes)
 */
class ReconcileVfd extends Command
{
    protected $signature = 'reconcile:vfd {--active : Only customers who logged in or moved money recently}';

    protected $description = 'Compare customer wallets with their VFD balances; freeze wallets higher than VFD';

    public function handle(ReconciliationService $reconciliation): int
    {
        if (!config('vfd.enabled')) {
            $this->info('VFD is switched off; nothing to check.');

            return self::SUCCESS;
        }

        $scope = $this->option('active') ? ReconciliationRun::SCOPE_ACTIVE : ReconciliationRun::SCOPE_ALL;

        try {
            $run = $reconciliation->start('schedule', null, $scope);
        } catch (ValidationException) {
            $this->warn('A reconciliation is already running.');

            return self::SUCCESS;
        }

        $run = $reconciliation->run($run);

        $this->info("Run #{$run->id} ({$scope}) {$run->status}: {$run->customers_checked} checked, {$run->matched} matched, {$run->differences} differences, {$run->wallets_frozen} frozen, {$run->in_progress} in progress, {$run->unreachable} unreachable.");

        return self::SUCCESS;
    }
}
