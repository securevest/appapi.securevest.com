<?php

namespace App\Jobs;

use App\Models\ReconciliationRun;
use App\Services\ReconciliationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** A reconciliation started from the dashboard runs here, off the web request. */
class RunReconciliation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;
    public int $tries = 1;

    public function __construct(public int $runId) {}

    public function handle(ReconciliationService $reconciliation): void
    {
        $run = ReconciliationRun::find($this->runId);

        if ($run && $run->status === ReconciliationRun::QUEUED) {
            $reconciliation->run($run);
        }
    }

    public function failed(\Throwable $e): void
    {
        ReconciliationRun::whereKey($this->runId)
            ->whereIn('status', [ReconciliationRun::QUEUED, ReconciliationRun::RUNNING])
            ->update(['status' => ReconciliationRun::FAILED, 'error' => mb_substr($e->getMessage(), 0, 1000), 'finished_at' => now()]);
    }
}
