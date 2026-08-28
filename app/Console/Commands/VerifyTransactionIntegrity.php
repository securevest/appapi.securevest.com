<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountLockService;
use App\Services\TransactionHashService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class VerifyTransactionIntegrity extends Command
{
    protected $signature = 'transactions:verify-integrity';
    protected $description = 'Verifies the transaction hash chain for every user, flagging any tampering.';

    public function handle(TransactionHashService $hashService, AccountLockService $accountLock): int
    {
        $flaggedCount = 0;
        $flagged = [];

        User::whereHas('transactions')->chunk(100, function ($users) use ($hashService, $accountLock, &$flaggedCount, &$flagged) {
            foreach ($users as $user) {
                $brokenAt = $hashService->verifyChainForUser($user->id);
                if (!empty($brokenAt)) {
                    $flaggedCount++;
                    $flagged[$user->id] = ['username' => $user->username, 'broken_at' => $brokenAt];

                    $accountLock->lock(
                        $user,
                        'Transaction hash chain integrity check failed at transaction IDs: ' . implode(', ', $brokenAt),
                    );
                }
            }
        });

        $this->info("Integrity check complete. {$flaggedCount} account(s) flagged.");

        if ($flaggedCount > 0) {
            $this->alertAdmins($flagged);
        }

        return self::SUCCESS;
    }

    private function alertAdmins(array $flagged): void
    {
        $adminEmail = env('ADMIN_ALERT_EMAIL');

        if (!$adminEmail) {
            \Illuminate\Support\Facades\Log::critical('Transaction chain integrity failure — accounts locked, but no ADMIN_ALERT_EMAIL configured to notify.', ['flagged' => $flagged]);
            return;
        }

        $lines = ["Transaction hash chain integrity check FAILED and locked " . count($flagged) . " account(s):\n"];

        foreach ($flagged as $userId => $info) {
            $lines[] = "- {$info['username']} (ID {$userId}): transaction IDs " . implode(', ', $info['broken_at']);
        }

        $lines[] = "\nThese accounts have been automatically suspended. Investigate immediately — this may indicate tampering, a data integrity bug, or an infrastructure misconfiguration (e.g. mismatched APP_KEY between environments).";

        Mail::raw(implode("\n", $lines), function ($message) use ($adminEmail) {
            $message->to($adminEmail)
                ->subject('🚨 SecureVest: Transaction integrity failure — accounts auto-suspended');
        });
    }
}