<?php

namespace App\Console\Commands;

use App\Exceptions\WalletBusyException;
use App\Models\CardOperation;
use App\Services\Cards\CardMoneyService;
use App\Support\WalletLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for card payments and refunds still open a few minutes after
 * they started. Also reports operations waiting for an admin for over an hour.
 * Never touches 'review' operations: those need a person.
 */
class SettleCardOperations extends Command
{
    protected $signature = 'cards:settle-operations';

    protected $description = 'Finish card payments and refunds still waiting for VFD';

    public function handle(CardMoneyService $money): int
    {
        $open = CardOperation::whereIn('status', [CardOperation::CHARGING, CardOperation::RESERVED, CardOperation::REFUND_PENDING])
            ->where('created_at', '<=', now()->subMinutes(2))
            ->orderBy('id')
            ->limit(200)
            ->get();

        foreach ($open as $op) {
            try {
                WalletLock::run($op->user_id, fn () => $money->settleOpen($op->fresh()));
            } catch (WalletBusyException) {
                // The customer is doing something right now; next run.
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $waiting = CardOperation::where('status', CardOperation::REVIEW)
            ->where('updated_at', '<=', now()->subHour())
            ->count();

        if ($waiting > 0) {
            Log::critical("Cards: {$waiting} card operation(s) waiting more than an hour for an admin to check the provider");
        }

        $this->info("Checked {$open->count()} open card operation(s); {$waiting} waiting for review.");

        return self::SUCCESS;
    }
}
