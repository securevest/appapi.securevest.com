<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountLockService;
use App\Services\TransactionHashService;
use Illuminate\Console\Command;

class VerifyTransactionIntegrity extends Command
{
    protected $signature = 'transactions:verify-integrity';
    protected $description = 'Verifies the transaction hash chain for every user, flagging any tampering.';

    public function handle(TransactionHashService $hashService, AccountLockService $accountLock): int
    {
        $flaggedCount = 0;

        User::whereHas('transactions')->chunk(100, function ($users) use ($hashService, $accountLock, &$flaggedCount) {
            foreach ($users as $user) {
                $brokenAt = $hashService->verifyChainForUser($user->id);

                if (!empty($brokenAt)) {
                    $flaggedCount++;

                    $accountLock->lock(
                        $user,
                        'Transaction hash chain integrity check failed at transaction IDs: ' . implode(', ', $brokenAt),
                    );
                }
            }
        });

        $this->info("Integrity check complete. {$flaggedCount} account(s) flagged.");
        return self::SUCCESS;
    }
}