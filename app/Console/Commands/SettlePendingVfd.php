<?php

namespace App\Console\Commands;

use App\Models\VfdTransfer;
use App\Services\Vfd\VfdMoveService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Re-asks VFD about transfers still pending (timeouts, "in progress" answers,
 * crashes after VFD answered). Each one that settles fires VfdTransferSettled,
 * which the savings and transfer code use to finish their side.
 *
 * Scheduled every 5 minutes. Safe to run by hand any time:
 *   php artisan vfd:settle-pending
 *   php artisan vfd:settle-pending --min-age=0
 */
class SettlePendingVfd extends Command
{
    private const ALERT_AFTER_MINUTES = 60;

    protected $signature = 'vfd:settle-pending {--min-age=120 : Only transfers older than this many seconds} {--limit=100}';
    protected $description = 'Re-check pending VFD transfers and settle them';

    public function handle(VfdMoveService $moves): int
    {
        if (!config('vfd.enabled')) {
            $this->info('VFD integration is switched off: nothing to settle.');
            return self::SUCCESS;
        }

        $stats = ['checked' => 0, 'settled' => 0, 'still_pending' => 0, 'errors' => 0];

        $pending = VfdTransfer::where('status', VfdTransfer::PENDING)
            ->where('created_at', '<=', now()->subSeconds((int) $this->option('min-age')))
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        foreach ($pending as $transfer) {
            $stats['checked']++;

            try {
                $fresh = $moves->recheck($transfer);

                if ($fresh->isPending()) {
                    $stats['still_pending']++;
                    $this->alertIfStale($fresh);
                } else {
                    $stats['settled']++;
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                report($e);
            }
        }

        $this->table(['checked', 'settled', 'still pending', 'errors'], [[
            $stats['checked'], $stats['settled'], $stats['still_pending'], $stats['errors'],
        ]]);

        Log::info('VFD settlement run finished', $stats);

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** One email per transfer, once it has been unresolved for an hour. */
    private function alertIfStale(VfdTransfer $transfer): void
    {
        if ($transfer->stale_alerted_at || $transfer->created_at->gt(now()->subMinutes(self::ALERT_AFTER_MINUTES))) {
            return;
        }

        $transfer->forceFill(['stale_alerted_at' => now()])->save();

        $to = config('vfd.alert_email');

        if (!$to) {
            Log::critical('VFD transfer unresolved for 1 hour+, and no VFD_ALERT_EMAIL / ADMIN_ALERT_EMAIL to notify', [
                'reference' => $transfer->reference,
            ]);
            return;
        }

        $body = implode("\n", [
            'A VFD transfer has been pending for over an hour. VFD has not confirmed success or failure.',
            '',
            'Reference:  ' . $transfer->reference,
            'Direction:  ' . $transfer->direction,
            'Purpose:    ' . $transfer->purpose,
            'Customer:   #' . $transfer->user_id,
            'Amount:     NGN ' . number_format((float) $transfer->amount, 2),
            'Created:    ' . $transfer->created_at->toDateTimeString(),
            'Checks:     ' . $transfer->check_attempts,
            '',
            'Action: check the VFD statement for this reference, or contact VFD. Do not refund until VFD confirms it failed.',
        ]);

        try {
            Mail::raw($body, fn ($m) => $m->to($to)->subject('SecureVest: VFD transfer unresolved for 1 hour+ (' . $transfer->reference . ')'));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}