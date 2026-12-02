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
use App\Models\Transaction;
use App\Models\TransferOrder;
use App\Models\User;
use App\Models\VfdInwardCredit;
use App\Services\Vfd\VfdClient;
use App\Support\TestAccounts;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Compares customers' Naira wallets with their real VFD account balances.
 *
 *   scope 'active'  every 30 minutes: customers who logged in or moved money recently
 *   scope 'all'     every night: every customer, including dormant accounts
 *
 * The wallet should mirror the VFD account exactly (savings sit in the corporate
 * account, so they are not part of it). A difference while something is still
 * waiting for the bank is "in progress" and usually clears itself.
 *
 * With nothing in flight:
 *   wallet MORE than VFD  the customer could spend money that is not there:
 *                         checked a second time, then the wallet is frozen
 *   VFD MORE than wallet  recorded for finance; nobody is at risk
 *
 * A customer who matches again has their earlier open items closed by themselves.
 * Admins are emailed about new differences and freezes, and get a summary
 * of every nightly run.
 */
class ReconciliationService
{
    /** Pause between VFD calls, so a run never floods VFD. */
    private int $pauseMicroseconds = 100_000;

    /** @var array<int, array<string, string>> new differences found in this run, for the email */
    private array $newDifferences = [];

    public function __construct(
        private VfdClient $vfd,
        private WalletGuard $guard,
        private AdminAlerts $alerts,
    ) {}

    public function withoutPause(): self
    {
        $this->pauseMicroseconds = 0;

        return $this;
    }

    /** @throws ValidationException when a run is already going */
    public function start(string $trigger, ?Admin $admin = null, string $scope = ReconciliationRun::SCOPE_ALL): ReconciliationRun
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
            'scope' => $scope,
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
        $this->newDifferences = [];

        $counts = ['customers_checked' => 0, 'matched' => 0, 'differences' => 0, 'in_progress' => 0, 'unreachable' => 0, 'wallets_frozen' => 0];
        $totals = ['wallet' => '0.00', 'vfd' => '0.00'];

        try {
            $this->customers($run->scope ?? ReconciliationRun::SCOPE_ALL)
                ->chunkById(200, function ($users) use ($run, &$counts, &$totals) {
                    foreach ($users as $user) {
                        $this->checkCustomer($run, $user, $counts, $totals);

                        if ($this->pauseMicroseconds > 0) {
                            usleep($this->pauseMicroseconds);
                        }
                    }
                });

            $extra = [];

            if (($run->scope ?? ReconciliationRun::SCOPE_ALL) === ReconciliationRun::SCOPE_ALL) {
                $account = (string) config('vfd.corporate_account');
                $corporate = null;

                if ($account !== '') {
                    $enquiry = $this->vfd->accountEnquiry($account);
                    $corporate = ($enquiry['success'] ?? false) ? $this->money($enquiry['account_balance']) : null;
                }

                $extra = [
                    'corporate_balance' => $corporate,
                    'savings_liability' => round((float) SavingsPlan::whereNotIn('user_id', TestAccounts::ids())
                        ->whereIn('status', ['active', 'matured'])
                        ->where('currency', 'NGN')
                        ->selectRaw('COALESCE(SUM(saved_amount + interest_earned), 0) as total')
                        ->value('total'), 2),
                ];
            }

            $run->update($counts + $extra + [
                'status' => ReconciliationRun::COMPLETED,
                'total_wallet_ngn' => $totals['wallet'],
                'total_vfd_ngn' => $totals['vfd'],
                'finished_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);

            $run->update($counts + [
                'status' => ReconciliationRun::FAILED,
                'error' => mb_substr($e->getMessage(), 0, 1000),
                'finished_at' => now(),
            ]);

            $this->alerts->send(
                "Reconciliation #{$run->id} failed",
                'The wallet-versus-VFD check stopped with an error before it finished.',
                ['Error' => mb_substr($e->getMessage(), 0, 300), 'Customers checked before it stopped' => $counts['customers_checked']],
            );

            return $run->fresh();
        }

        $run = $run->fresh();
        $this->report($run);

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

    private function customers(string $scope)
    {
        $query = User::query()
            ->where('is_tester', false)
            ->whereNotNull('vfd_account_number')
            ->where('vfd_account_number', '!=', '');

        if ($scope === ReconciliationRun::SCOPE_ACTIVE) {
            $since = now()->subHours(max(1, (int) config('wallet_guard.active_hours', 48)));

            $query->where(fn ($q) => $q
                ->where('last_login_at', '>=', $since)
                ->orWhereIn('id', Transaction::select('user_id')->where('created_at', '>=', $since)));
        }

        return $query->orderBy('id');
    }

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
            $this->closeCleared($run, $user);

            return;
        }

        $inFlight = $this->inFlight($user);
        $outcome = $inFlight ? ReconciliationItem::IN_PROGRESS : ReconciliationItem::DIFFERENCE;
        $counts[$outcome === ReconciliationItem::IN_PROGRESS ? 'in_progress' : 'differences']++;

        $item = $this->item($run, $user, $wallet, $vfd, $outcome, $inFlight ?: null);

        if ($outcome === ReconciliationItem::DIFFERENCE && $item->is_new) {
            $this->newDifferences[$item->id] = [
                'Customer' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) . ' (@' . $user->username . ')',
                'VFD account' => (string) $user->vfd_account_number,
                'Wallet' => '₦' . number_format((float) $wallet, 2),
                'VFD' => '₦' . number_format((float) $vfd, 2),
                'Action' => $this->kobo($wallet) > $this->kobo($vfd) ? 'Wallet higher' : 'VFD higher',
            ];
        }

        if ($outcome === ReconciliationItem::DIFFERENCE && $this->kobo($wallet) > $this->kobo($vfd)) {
            if ($this->freezeIfConfirmed($user, $item)) {
                $counts['wallets_frozen']++;

                if (isset($this->newDifferences[$item->id])) {
                    $this->newDifferences[$item->id]['Action'] = 'Wallet higher: FROZEN';
                } else {
                    $this->newDifferences[$item->id] = [
                        'Customer' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) . ' (@' . $user->username . ')',
                        'VFD account' => (string) $user->vfd_account_number,
                        'Wallet' => '₦' . number_format((float) $wallet, 2),
                        'VFD' => '₦' . number_format((float) $vfd, 2),
                        'Action' => 'Wallet higher: FROZEN',
                    ];
                }
            }
        }
    }

    /**
     * Wallet higher than VFD with nothing in flight. Checked once more with fresh
     * numbers (a payment may have landed between the two reads), then frozen.
     */
    private function freezeIfConfirmed(User $user, ReconciliationItem $item): bool
    {
        if (!config('wallet_guard.auto_freeze', true) || $user->wallet_frozen_at !== null) {
            return false;
        }

        $threshold = (int) round(((float) config('wallet_guard.freeze_threshold', 1)) * 100);
        $fresh = $user->fresh();

        if (!$fresh || $this->inFlight($fresh) !== []) {
            return false;
        }

        $enquiry = $this->vfd->accountEnquiry((string) $fresh->vfd_account_number);

        if (!($enquiry['success'] ?? false)) {
            return false;
        }

        $wallet = $this->money($fresh->ngn_balance);
        $vfd = $this->money($enquiry['account_balance']);

        if ($this->kobo($wallet) - $this->kobo($vfd) < max(1, $threshold)) {
            return false;
        }

        $freeze = $this->guard->freeze(
            $fresh,
            'Wallet ₦' . number_format((float) $wallet, 2) . ' is higher than the VFD account ₦' . number_format((float) $vfd, 2)
                . ' with nothing waiting for the bank (reconciliation run #' . $item->reconciliation_run_id . ').',
            $item,
            $wallet,
            $vfd,
        );

        if (!$freeze) {
            return false;
        }

        $item->forceFill(['froze_wallet' => true])->save();

        return true;
    }

    /** The customer matches VFD again: earlier open items for them are closed. */
    private function closeCleared(ReconciliationRun $run, User $user): void
    {
        ReconciliationItem::where('user_id', $user->id)
            ->where('status', 'open')
            ->where('reconciliation_run_id', '<', $run->id)
            ->update([
                'status' => 'resolved',
                'resolution_notes' => "Matched VFD again in run #{$run->id}.",
                'resolved_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /** Anything for this customer still waiting for the bank (also used by WalletBalanceService). */
    public function inFlight(User $user): array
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

    private function item(ReconciliationRun $run, User $user, string $wallet, ?string $vfd, string $outcome, ?array $inFlight): ReconciliationItem
    {
        // New = not already open for this customer from an earlier run (so the 30-minute
        // check does not email about the same customer every half hour).
        $alreadyOpen = ReconciliationItem::where('user_id', $user->id)
            ->where('outcome', $outcome)
            ->where('status', 'open')
            ->where('reconciliation_run_id', '<', $run->id)
            ->exists();

        return ReconciliationItem::create([
            'reconciliation_run_id' => $run->id,
            'user_id' => $user->id,
            'vfd_account_number' => (string) $user->vfd_account_number,
            'wallet_balance' => $wallet,
            'vfd_balance' => $vfd,
            'difference' => $vfd === null ? null : $this->fromKobo($this->kobo($vfd) - $this->kobo($wallet)),
            'outcome' => $outcome,
            'is_new' => !$alreadyOpen,
            'in_flight' => $inFlight,
        ]);
    }

    /**
     * Emails:
     *   new differences or freezes (any run)          alert straight away
     *   the nightly full run (scheduled, scope all)   a summary every night, even when all is well
     */
    private function report(ReconciliationRun $run): void
    {
        $nightly = $run->trigger === 'schedule' && $run->scope === ReconciliationRun::SCOPE_ALL;
        $new = array_values($this->newDifferences);

        if ($new === [] && !$nightly) {
            return;
        }

        if ($new !== []) {
            Log::critical("Reconciliation #{$run->id}: " . count($new) . " new difference(s), {$run->wallets_frozen} wallet(s) frozen");
        }

        $subject = $new !== []
            ? ($run->wallets_frozen > 0 ? "{$run->wallets_frozen} wallet(s) frozen, " : '') . count($new) . ' new wallet difference(s)'
            : 'Nightly reconciliation: all clear';

        $this->alerts->send(
            $subject,
            $new !== []
                ? 'These customers\' wallets do not match their VFD accounts, with nothing waiting for the bank. A wallet higher than VFD is frozen so the customer cannot spend money that is not there; compliance lifts the freeze from the customer page once it is explained.'
                : 'Every customer wallet checked tonight matches VFD, or is only waiting for the bank.',
            [
                'Run' => '#' . $run->id . ' (' . ($run->scope === ReconciliationRun::SCOPE_ACTIVE ? 'recently active customers' : 'every customer') . ')',
                'Customers checked' => $run->customers_checked,
                'Matched' => $run->matched,
                'Differences (nothing in flight)' => $run->differences,
                'Wallets frozen this run' => $run->wallets_frozen,
                'Waiting for the bank' => $run->in_progress,
                'VFD did not answer' => $run->unreachable,
            ],
            $new,
            $new !== [] ? 'Open the dashboard > Reconciliation to resolve each difference.' : null,
        );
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
