<?php

namespace App\Console\Commands;

use App\Services\ReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/** The daily reconciliation (scheduled), run directly on the worker. */
class ReconcileVfd extends Command
{
    protected $signature = 'reconcile:vfd';

    protected $description = 'Compare every customer wallet with their VFD balance';

    public function handle(ReconciliationService $reconciliation): int
    {
        try {
            $run = $reconciliation->start('schedule');
        } catch (ValidationException) {
            $this->warn('A reconciliation is already running.');

            return self::SUCCESS;
        }

        $run = $reconciliation->run($run);

        $this->info("Run #{$run->id} {$run->status}: {$run->customers_checked} checked, {$run->matched} matched, {$run->differences} differences, {$run->in_progress} in progress, {$run->unreachable} unreachable.");

        return self::SUCCESS;
    }
}
