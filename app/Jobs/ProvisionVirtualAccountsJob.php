<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\BankSimulatorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProvisionVirtualAccountsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = [10, 30, 60];

    public function __construct(private int $userId) {}

    public function handle(BankSimulatorService $bankSimulator): void
    {
        $user = User::find($this->userId);

        if (!$user) {
            return; // user deleted between dispatch and execution — nothing to do
        }

        $accounts = $bankSimulator->provisionAccountsFor($user);

        ActivityLogger::log(
            userId: $user->id,
            action: 'virtual_accounts_provisioned',
            description: count($accounts) . ' virtual account(s) provisioned (queued)',
        );
    }

    public function failed(\Throwable $exception): void
    {
        ActivityLogger::log(
            userId: $this->userId,
            action: 'virtual_accounts_provisioning_failed',
            description: 'Account provisioning failed after retries: ' . $exception->getMessage(),
        );

        report($exception);
    }
}