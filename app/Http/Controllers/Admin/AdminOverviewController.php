<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillPayment;
use App\Models\KycAddressSubmission;
use App\Models\PoolCheck;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WalletFreeze;
use App\Services\VfdSwitch;
use App\Support\TestAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 *   GET admin/overview   every admin role
 *
 * What needs attention and how SecureVest is doing today. Each section is
 * only included for the roles that can act on it:
 *
 *   customers, vfd             everyone
 *   kyc                        super admin, compliance
 *   bills, reconciliation,
 *   pool, money                super admin, finance
 *   frozen wallets             super admin, finance, compliance
 */
class AdminOverviewController extends Controller
{
    public function __construct(private VfdSwitch $vfd) {}

    public function index(Request $request)
    {
        $role = (string) $request->user()->role;
        $can = fn (string ...$roles) => $role === 'super_admin' || in_array($role, $roles, true);

        $today = Carbon::today();

        $vfd = $this->vfd->status();

        $data = [
            'generated_at' => now()->toIso8601String(),
            'vfd' => [
                'enabled' => $vfd['enabled'],
                'keys_configured' => $vfd['keys_configured'],
            ],
            'customers' => $this->customers($today),
            'attention' => [],
        ];

        if ($can('compliance')) {
            $oldest = KycAddressSubmission::where('status', KycAddressSubmission::PENDING)->min('created_at');

            $data['attention']['kyc_reviews'] = [
                'count' => KycAddressSubmission::where('status', KycAddressSubmission::PENDING)->count(),
                'oldest_at' => $oldest ? Carbon::parse($oldest)->toIso8601String() : null,
            ];
        }

        if ($can('finance')) {
            $review = BillPayment::whereNotIn('user_id', TestAccounts::ids())->where('status', BillPayment::REVIEW);

            $data['attention']['bills_review'] = [
                'count' => (clone $review)->count(),
                'amount' => (float) (clone $review)->sum('amount'),
            ];

            $data['attention']['reconciliation'] = [
                'open_differences' => ReconciliationItem::where('outcome', ReconciliationItem::DIFFERENCE)->where('status', 'open')->count(),
                'last_run' => $this->lastRun(),
            ];

            $data['pool'] = $this->lastPoolCheck();
            $data['money'] = $this->money($today);
        }

        if ($can('finance', 'compliance')) {
            $data['attention']['frozen_wallets'] = [
                'count' => WalletFreeze::whereNotIn('user_id', TestAccounts::ids())->whereNull('unfrozen_at')->distinct('user_id')->count('user_id'),
            ];
        }

        return response()->json($data);
    }

    private function customers(Carbon $today): array
    {
        $byTier = User::query()
            ->where('is_tester', false)
            ->selectRaw('tier, COUNT(*) as total')
            ->groupBy('tier')
            ->pluck('total', 'tier');

        return [
            'total' => (int) $byTier->sum(),
            'new_today' => User::where('is_tester', false)->where('created_at', '>=', $today)->count(),
            'new_7_days' => User::where('is_tester', false)->where('created_at', '>=', $today->copy()->subDays(6))->count(),
            'by_tier' => collect([0, 1, 2, 3])->mapWithKeys(fn ($t) => [(string) $t => (int) ($byTier[$t] ?? 0)]),
        ];
    }

    private function money(Carbon $today): array
    {
        $base = Transaction::whereNotIn('user_id', TestAccounts::ids())
            ->where('currency', 'NGN')
            ->where('status', 'successful')
            ->where('created_at', '>=', $today);

        return [
            'money_in_today' => (float) (clone $base)->where('type', 'credit')->sum('amount'),
            'money_out_today' => (float) (clone $base)->where('type', 'debit')->sum('total_amount'),
            'transactions_today' => (clone $base)->count(),
            'wallets_total' => (float) User::where('is_tester', false)->sum('ngn_balance'),
        ];
    }

    private function lastRun(): ?array
    {
        $run = ReconciliationRun::whereIn('status', [ReconciliationRun::COMPLETED, ReconciliationRun::FAILED])
            ->latest('id')
            ->first();

        return $run ? [
            'id' => $run->id,
            'status' => $run->status,
            'customers_checked' => (int) $run->customers_checked,
            'differences' => (int) $run->differences,
            'finished_at' => $run->finished_at ? Carbon::parse($run->finished_at)->toIso8601String() : null,
        ] : null;
    }

    private function lastPoolCheck(): ?array
    {
        $check = PoolCheck::latest('id')->first();

        return $check ? [
            'status' => $check->status,
            'corporate_balance' => $check->corporate_balance !== null ? (float) $check->corporate_balance : null,
            'total_owed' => (float) $check->total_owed,
            'cover' => $check->cover !== null ? (float) $check->cover : null,
            'checked_at' => $check->created_at?->toIso8601String(),
        ] : null;
    }
}
