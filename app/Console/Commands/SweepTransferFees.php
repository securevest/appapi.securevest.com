<?php

namespace App\Console\Commands;

use App\Exceptions\WalletBusyException;
use App\Mail\AdminSecurityMail;
use App\Models\TransferOrder;
use App\Services\TransferService;
use App\Support\WalletLock;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Moves transfer charges that couldn't be swept straight away from customers'
 * VFD accounts to the corporate account. Emails finance once about any still
 * unswept after 12 attempts (about an hour).
 */
class SweepTransferFees extends Command
{
    protected $signature = 'transfers:sweep-fees';
    protected $description = 'Sweep pending transfer charges to the SecureVest corporate account';

    public function handle(TransferService $transfers): int
    {
        if (!config('vfd.enabled')) {
            $this->info('VFD integration is switched off: nothing to sweep.');
            return self::SUCCESS;
        }

        $orders = TransferOrder::where('fee_status', TransferOrder::FEE_PENDING)
            ->where('created_at', '>=', now()->subDays(7))
            ->orderBy('id')
            ->limit(100)
            ->get();

        foreach ($orders as $order) {
            try {
                WalletLock::run($order->user_id, fn () => $transfers->sweepFee($order->fresh()));
            } catch (WalletBusyException $e) {
                // Busy customer: next run.
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $this->alertStuck();
        $this->info("Checked {$orders->count()} pending fee sweep(s).");

        return self::SUCCESS;
    }

    private function alertStuck(): void
    {
        $stuck = TransferOrder::where('fee_status', TransferOrder::FEE_PENDING)
            ->where('fee_attempts', '>=', 12)
            ->whereNull('fee_alerted_at')
            ->get();

        $to = config('vfd.alert_email');

        if ($stuck->isEmpty() || !$to) {
            return;
        }

        $lines = ["{$stuck->count()} transfer charge sweep(s) have failed repeatedly. The customers paid the charges in their wallets, but the money is still in their VFD accounts:"];

        foreach ($stuck as $o) {
            $lines[] = "Order #{$o->id} ({$o->reference}): ₦{$o->fee_total} from customer #{$o->user_id}.";
        }

        $lines[] = 'Check the customers\' VFD balances. The job keeps retrying every 5 minutes.';

        try {
            Mail::to($to)->send(new AdminSecurityMail('SecureVest: transfer charges not swept', $lines));
            TransferOrder::whereKey($stuck->pluck('id'))->update(['fee_alerted_at' => now()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}