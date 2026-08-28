<?php

namespace App\Console\Commands;

use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionHashService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class VerifyTransactionChains extends Command
{
    protected $signature = 'transactions:verify-chains';
    protected $description = 'Verify every user\'s transaction hash chain integrity and alert if any are broken.';

    public function handle(TransactionHashService $service): int
    {
        $userIds = Transaction::select('user_id')->distinct()->pluck('user_id');
        $broken = [];

        $this->info("Checking chain integrity for {$userIds->count()} user(s)...");

        foreach ($userIds as $userId) {
            $result = $service->verifyChainForUser($userId);
            if (!empty($result)) {
                $broken[$userId] = $result;
            }
        }

        if (empty($broken)) {
            $this->info('All transaction chains are intact.');
            return self::SUCCESS;
        }

        $this->error('Broken chains detected for ' . count($broken) . ' user(s):');
        foreach ($broken as $userId => $brokenIds) {
            $this->line("  User {$userId}: transactions " . implode(', ', $brokenIds));
        }

        $this->alertAdmins($broken);

        return self::FAILURE;
    }

    private function alertAdmins(array $broken): void
    {
        $adminEmail = config('mail.admin_alert_email', env('ADMIN_ALERT_EMAIL'));

        if (!$adminEmail) {
            \Illuminate\Support\Facades\Log::critical('Transaction chain integrity failure detected, but no ADMIN_ALERT_EMAIL configured to notify.', ['broken' => $broken]);
            return;
        }

        Mail::raw($this->buildAlertBody($broken), function ($message) use ($adminEmail) {
            $message->to($adminEmail)
                ->subject('🚨 SecureVest: Transaction hash chain integrity failure detected');
        });
    }

    private function buildAlertBody(array $broken): string
    {
        $lines = ["Transaction hash chain integrity check failed for " . count($broken) . " user(s):\n"];

        foreach ($broken as $userId => $brokenIds) {
            $user = User::find($userId);
            $identifier = $user ? "{$user->username} (ID {$userId})" : "User ID {$userId}";
            $lines[] = "- {$identifier}: transaction IDs " . implode(', ', $brokenIds);
        }

        $lines[] = "\nInvestigate immediately. This may indicate tampering, a data integrity bug, or an infrastructure misconfiguration (e.g. mismatched APP_KEY between environments).";

        return implode("\n", $lines);
    }
}