<?php

namespace App\Console\Commands;

use App\Exceptions\WalletBusyException;
use App\Models\BillPayment;
use App\Services\Bills\BillPaymentService;
use App\Support\WalletLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for bill payments still open a few minutes after they started:
 *   charging / reserved   ask VFD; the bill was not bought, so the money goes back
 *   refund_pending        retry sending the money back from the corporate account
 *   charged (10+ min)     the request died while buying: held for review
 *
 * Never touches 'review' bills: those need a person to check the provider.
 * Reports any waiting for review for over an hour.
 */
class ResolvePendingBillPayments extends Command
{
    protected $signature = 'bills:resolve-pending';

    protected $description = 'Finish bill payments and refunds still waiting for VFD';

    public function handle(BillPaymentService $bills): int
    {
        $open = BillPayment::whereIn('status', [BillPayment::CHARGING, BillPayment::RESERVED, BillPayment::REFUND_PENDING, BillPayment::CHARGED])
            ->where('created_at', '<=', now()->subMinutes(2))
            ->orderBy('id')
            ->limit(200)
            ->get();

        foreach ($open as $bill) {
            try {
                WalletLock::run($bill->user_id, fn () => $bills->settleOpen($bill->fresh()));
            } catch (WalletBusyException) {
                // The customer is doing something right now; next run.
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $waiting = BillPayment::where('status', BillPayment::REVIEW)
            ->where('updated_at', '<=', now()->subHour())
            ->count();

        if ($waiting > 0) {
            Log::critical("Bills: {$waiting} bill payment(s) waiting more than an hour for an admin to check the provider");
        }

        $this->info("Checked {$open->count()} open bill payment(s); {$waiting} waiting for review.");

        return self::SUCCESS;
    }
}
