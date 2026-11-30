<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\BillPayment;
use App\Models\CardOperation;
use App\Models\CurrencyConversion;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Models\TransferOrder;
use App\Models\User;
use App\Models\VfdInwardCredit;
use App\Services\Vfd\VfdClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Compares every customer's Naira wallet with their real VFD account balance.
 *
 * The wallet is meant to mirror the VFD account exactly (savings sit in the
 * corporate account, so they are not part of it). A difference while something
 * is still waiting for the bank is "in progress" and usually clears itself;
 * a difference with nothing in flight needs finance.
 *
 * Also records the corporate account balance next to what SecureVest owes
 * savers, so finance can see the cover.
 */
class ReconciliationService
{
    /** Pause between VFD calls, so a run never floods VFD. */
    private int $pauseMicroseconds = 100_000;

    public function __construct(private VfdClient $vfd) {}

    public function withoutPause(): self
    {
        $this->pauseMicroseconds = 0;

        return $this;
    }

    /** @throws ValidationException when a run is already going */
    public function start(string $trigger, ?Admin $admin = null): ReconciliationRun
    {
        $busy = ReconciliationRun::whereIn('status', [ReconciliationRun::QUEUED, ReconciliationRun::RUNNING])
            ->where('created_at', '>=', now()->subHours(2))
            ->exists();

        if ($busy) {
            throw ValidationException::withMessages(['run' => ['A reconciliation is already running. Wait for it to finish.']]);
        }

        return ReconciliationRun::create([
            'status' => ReconciliationRun::QUEUED,
            'trigger' => $trigger,
            'started_by_admin_id' => $admin?->id,
        ]);
    }

    public function run(ReconciliationRun $run): ReconciliationRun
    {
        if (!config('vfd.enabled')) {
            $run->update(['status' => ReconciliationRun::SKIPPED, 'error' => 'VFD is switched off (VFD_ENABLED=false).', 'finished_at' => now()]);

            return $run->fresh();
        }

        $run->update(['status' => ReconciliationRun::RUNNING, 'started_at' => now()]);

        $counts = ['customers_checked' => 0, 'matched' => 0, 'differences' => 0, 'in_progress' => 0, 'unreachable' => 0];
        $totals = ['wallet' => '0.00', 'vfd' => '0.00'];

        try {
            User::query()
                ->whereNotNull('vfd_account_number')
                ->where('vfd_account_number', '!=', '')
                ->orderBy('id')
                ->chunkById(200, function ($users) use ($run, &$counts, &$totals) {
                    foreach ($users as $user) {
                        $this->checkCustomer($run, $user, $counts, $totals);

                        if ($this->pauseMicroseconds > 0) {
                            usleep($this->pauseMicroseconds);
                        }
                    }
                });

            $corporate = null;
            $account = (string) config('vfd.corporate_account');

            if ($account !== '') {
                $enquiry = $this->vfd->accountEnquiry($account);
                $corporate = ($enquiry['success'] ?? false) ? $this->money($enquiry['account_balance']) : null;
            }

            $savings = (float) SavingsPlan::whereIn('status', ['active', 'matured'])
                ->where('currency', 'NGN')
                ->selectRaw('COALESCE(SUM(saved_amount + interest_earned), 0) as total')
                ->value('total');

            $run->update($counts + [
                'status' => ReconciliationRun::COMPLETED,
                'total_wallet_ngn' => $totals['wallet'],
                'total_vfd_ngn' => $totals['vfd'],
                'corporate_balance' => $corporate,
                'savings_liability' => round($savings, 2),
                'finished_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);

            $run->update($counts + [
                'status' => ReconciliationRun::FAILED,
                'error' => mb_substr($e->getMessage(), 0, 1000),
                'finished_at' => now(),
            ]);

            return $run->fresh();
        }

        $run = $run->fresh();

        if ($run->differences > 0) {
            $this->alert($run);
        }

        return $run;
    }

    public function resolve(ReconciliationItem $item, Admin $admin, string $notes): ReconciliationItem
    {
        if ($item->status === 'resolved') {
            throw ValidationException::withMessages(['notes' => ['This item is already resolved.']]);
        }

        $item->forceFill([
            'status' => 'resolved',
            'resolved_by_admin_id' => $admin->id,
            'resolution_notes' => mb_substr(trim($notes), 0, 1000),
            'resolved_at' => now(),
        ])->save();

        return $item->fresh();
    }

    // ─────────────────────────────────────────────────────────────────────

    private function checkCustomer(ReconciliationRun $run, User $user, array &$counts, array &$totals): void
    {
        $counts['customers_checked']++;
        $wallet = $this->money($user->ngn_balance);
        $totals['wallet'] = $this->add($totals['wallet'], $wallet);

        $enquiry = $this->vfd->accountEnquiry((string) $user->vfd_account_number);

        if (!($enquiry['success'] ?? false)) {
            $counts['unreachable']++;
            $this->item($run, $user, $wallet, null, ReconciliationItem::UNREACHABLE, null);

            return;
        }

        $vfd = $this->money($enquiry['account_balance']);
        $totals['vfd'] = $this->add($totals['vfd'], $vfd);

        if ($this->kobo($vfd) === $this->kobo($wallet)) {
            $counts['matched']++;

            return;
        }

        $inFlight = $this->inFlight($user);
        $outcome = $inFlight ? ReconciliationItem::IN_PROGRESS : ReconciliationItem::DIFFERENCE;
        $counts[$outcome === ReconciliationItem::IN_PROGRESS ? 'in_progress' : 'differences']++;

        $this->item($run, $user, $wallet, $vfd, $outcome, $inFlight ?: null);
    }

    /** Anything for this customer still waiting for the bank. */
    private function inFlight(User $user): array
    {
        $found = [
            'savings_movements' => SavingsMovement::where('user_id', $user->id)->where('status', SavingsMovement::RESERVED)->count(),
            'transfers' => TransferOrder::where('user_id', $user->id)->where('status', TransferOrder::PENDING)->count(),
            'transfer_fees' => TransferOrder::where('user_id', $user->id)->where('fee_status', TransferOrder::FEE_PENDING)->count(),
            'conversions' => CurrencyConversion::where('user_id', $user->id)->where('status', CurrencyConversion::RESERVED)->count(),
            'bill_payments' => BillPayment::where('user_id', $user->id)
                ->whereIn('status', [BillPayment::CHARGING, BillPayment::RESERVED, BillPayment::REFUND_PENDING])
                ->count(),
            'card_payments' => CardOperation::where('user_id', $user->id)
                ->whereIn('status', [CardOperation::CHARGING, CardOperation::RESERVED, CardOperation::REFUND_PENDING])
                ->count(),
            'deposits' => $this->depositsTrackPerUser()
                ? VfdInwardCredit::where('user_id', $user->id)->whereIn('status', ['received', 'held'])->count()
                : 0,
        ];

        return array_filter($found);
    }

    private function item(ReconciliationRun $run, User $user, string $wallet, ?string $vfd, string $outcome, ?array $inFlight): void
    {
        ReconciliationItem::create([
            'reconciliation_run_id' => $run->id,
            'user_id' => $user->id,
            'vfd_account_number' => (string) $user->vfd_account_number,
            'wallet_balance' => $wallet,
            'vfd_balance' => $vfd,
            'difference' => $vfd === null ? null : $this->fromKobo($this->kobo($vfd) - $this->kobo($wallet)),
            'outcome' => $outcome,
            'in_flight' => $inFlight,
        ]);
    }

    private function alert(ReconciliationRun $run): void
    {
        Log::critical("Reconciliation #{$run->id}: {$run->differences} customer wallet(s) do not match VFD");

        $to = config('vfd.alert_email');

        if (!$to) {
            return;
        }

        try {
            Mail::raw(
                "Reconciliation #{$run->id} finished at " . $run->finished_at?->format('j M Y H:i') . ".\n\n"
                . "Customers checked: {$run->customers_checked}\n"
                . "Wallets that do not match VFD (nothing in flight): {$run->differences}\n"
                . "Still waiting for the bank: {$run->in_progress}\n"
                . "VFD did not answer: {$run->unreachable}\n\n"
                . 'Open the SecureVest dashboard > Reconciliation to see each customer.',
                fn ($m) => $m->to($to)->subject("SecureVest reconciliation: {$run->differences} difference(s)"),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function money(mixed $value): string
    {
        return $this->fromKobo($this->kobo($value));
    }

    /** Whole kobo, so comparisons never suffer from floating point. */
    private function kobo(mixed $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    private function fromKobo(int $kobo): string
    {
        $sign = $kobo < 0 ? '-' : '';
        $kobo = abs($kobo);

        return $sign . intdiv($kobo, 100) . '.' . str_pad((string) ($kobo % 100), 2, '0', STR_PAD_LEFT);
    }

    private function add(string $a, string $b): string
    {
        return $this->fromKobo($this->kobo($a) + $this->kobo($b));
    }

    private ?bool $depositsPerUser = null;

    /** Only count held deposits if the inward credits table links them to a customer. */
    private function depositsTrackPerUser(): bool
    {
        return $this->depositsPerUser ??= Schema::hasColumn('vfd_inward_credits', 'user_id');
    }
}
