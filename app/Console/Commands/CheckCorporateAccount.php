<?php

namespace App\Console\Commands;

use App\Services\PoolCheckService;
use Illuminate\Console\Command;

/** The daily corporate account check, emailed to admins. */
class CheckCorporateAccount extends Command
{
    protected $signature = 'reconcile:check-pool {--no-email : Record the check without emailing}';

    protected $description = 'Compare the corporate account with what SecureVest owes and email admins';

    public function handle(PoolCheckService $pool): int
    {
        $check = $pool->run(!$this->option('no-email'));

        $this->info("Check #{$check->id}: {$check->status}. Corporate " . ($check->corporate_balance ?? 'unavailable') . ", owed {$check->total_owed}.");

        return self::SUCCESS;
    }
}
