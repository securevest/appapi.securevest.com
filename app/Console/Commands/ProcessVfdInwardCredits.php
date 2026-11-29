<?php

namespace App\Console\Commands;

use App\Mail\AdminSecurityMail;
use App\Models\VfdInwardCredit;
use App\Services\Vfd\VfdInwardCreditProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/**
 * Retries deposits that couldn't be credited straight away, and emails
 * finance once about any still held after an hour.
 */
class ProcessVfdInwardCredits extends Command
{
    protected $signature = 'vfd:process-inward-credits';
    protected $description = 'Retry held or unprocessed VFD deposits, and alert on any held for over an hour';

    public function handle(VfdInwardCreditProcessor $processor): int
    {
        $ids = VfdInwardCredit::whereIn('status', [VfdInwardCredit::RECEIVED, VfdInwardCredit::HELD])
            ->where('created_at', '>=', now()->subDays(7))
            ->orderBy('id')
            ->limit(200)
            ->pluck('id');

        $counts = [];

        foreach ($ids as $id) {
            try {
                $status = $processor->process(VfdInwardCredit::findOrFail($id));
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            } catch (\Throwable $e) {
                report($e);
                $this->error("Deposit {$id} failed: {$e->getMessage()}");
            }
        }

        $this->info('Processed ' . $ids->count() . ' deposit(s). ' . json_encode($counts));

        $this->alertStale();

        return self::SUCCESS;
    }

    private function alertStale(): void
    {
        $stale = VfdInwardCredit::where('status', VfdInwardCredit::HELD)
            ->whereNull('alerted_at')
            ->where('created_at', '<=', now()->subHour())
            ->orderBy('id')
            ->get();

        $to = config('vfd.alert_email');

        if ($stale->isEmpty() || !$to) {
            return;
        }

        $lines = ["{$stale->count()} VFD deposit(s) have been held for over an hour and are not yet in customers' wallets:"];

        foreach ($stale as $c) {
            $lines[] = "#{$c->id}: ₦{$c->amount} to account ending " . substr($c->account_number, -4) . " (received {$c->created_at}). {$c->reason}";
        }

        $lines[] = 'They are retried every 5 minutes. Check the VFD account and the vfd_inward_credits table.';

        try {
            Mail::to($to)->send(new AdminSecurityMail('SecureVest: VFD deposits held', $lines));
            VfdInwardCredit::whereKey($stale->pluck('id'))->update(['alerted_at' => now()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}