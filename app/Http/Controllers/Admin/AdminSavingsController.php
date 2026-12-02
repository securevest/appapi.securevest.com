<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SavingsMovement;
use App\Models\SavingsPlan;
use App\Services\SavingsSettingsService;
use App\Support\TestAccounts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Savings on the dashboard (finance, support, super admin). Read-only.
 *
 *   GET admin/savings/summary
 *   GET admin/savings/plans?type=&status=&search=&maturing_within=
 *   GET admin/savings/movements?status=
 */
class AdminSavingsController extends Controller
{
    public function __construct(private SavingsSettingsService $settings) {}

    public function summary()
    {
        $byType = SavingsPlan::whereNotIn('user_id', TestAccounts::ids())->where('status', 'active')
            ->selectRaw('type, COUNT(*) as plans, COALESCE(SUM(saved_amount), 0) as saved, COALESCE(SUM(interest_earned), 0) as interest')
            ->groupBy('type')
            ->get()
            ->keyBy('type');

        $types = collect(['fixed', 'flexi', 'target'])->mapWithKeys(fn ($t) => [$t => [
            'plans' => (int) ($byType[$t]->plans ?? 0),
            'saved' => round((float) ($byType[$t]->saved ?? 0), 2),
            'interest_earned' => round((float) ($byType[$t]->interest ?? 0), 2),
        ]]);

        // Interest Fixed plans will earn at maturity (simple interest, before tax).
        $fixedInterestAtMaturity = (float) SavingsPlan::whereNotIn('user_id', TestAccounts::ids())->where('status', 'active')
            ->where('type', 'fixed')
            ->where('interest_disabled', false)
            ->selectRaw('COALESCE(SUM(COALESCE(principal_amount, saved_amount) * COALESCE(interest_rate, 0) / 100 * COALESCE(tenure_days, 0) / 365), 0) as total')
            ->value('total');

        $wht = (float) $this->settings->get('withholding_tax_rate', 10);

        $maturing = fn (int $days) => SavingsPlan::whereNotIn('user_id', TestAccounts::ids())->where('status', 'active')
            ->where('type', 'fixed')
            ->whereBetween('maturity_date', [now()->toDateString(), now()->addDays($days)->toDateString()])
            ->selectRaw('COUNT(*) as plans, COALESCE(SUM(saved_amount), 0) as saved')
            ->first();

        $week = $maturing(7);
        $month = $maturing(30);

        $movements = SavingsMovement::whereNotIn('user_id', TestAccounts::ids())->whereIn('status', [SavingsMovement::RESERVED, SavingsMovement::REVIEW])
            ->selectRaw('status, COUNT(*) as total, COALESCE(SUM(amount), 0) as amount')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        return response()->json([
            'types' => $types,
            'total_saved' => round($types->sum('saved'), 2),
            'total_interest_earned' => round($types->sum('interest_earned'), 2),
            'customers_saving' => SavingsPlan::whereNotIn('user_id', TestAccounts::ids())->where('status', 'active')->distinct()->count('user_id'),
            'fixed_interest_at_maturity' => [
                'gross' => round($fixedInterestAtMaturity, 2),
                'withholding_tax_rate' => $wht,
                'net' => round($fixedInterestAtMaturity * (1 - $wht / 100), 2),
            ],
            'maturing' => [
                'next_7_days' => ['plans' => (int) $week->plans, 'saved' => round((float) $week->saved, 2)],
                'next_30_days' => ['plans' => (int) $month->plans, 'saved' => round((float) $month->saved, 2)],
            ],
            'overdue_maturities' => SavingsPlan::whereNotIn('user_id', TestAccounts::ids())->where('status', 'active')->where('type', 'fixed')->where('maturity_date', '<', now()->toDateString())->count(),
            'movements' => [
                'waiting_for_bank' => ['count' => (int) ($movements[SavingsMovement::RESERVED]->total ?? 0), 'amount' => round((float) ($movements[SavingsMovement::RESERVED]->amount ?? 0), 2)],
                'needs_review' => ['count' => (int) ($movements[SavingsMovement::REVIEW]->total ?? 0), 'amount' => round((float) ($movements[SavingsMovement::REVIEW]->amount ?? 0), 2)],
            ],
        ]);
    }

    public function plans(Request $request)
    {
        $data = $request->validate([
            'type' => ['nullable', Rule::in(['fixed', 'flexi', 'target'])],
            'status' => ['nullable', Rule::in(['active', 'completed', 'cancelled', 'withdrawn', 'matured'])],
            'search' => ['nullable', 'string', 'max:100'],
            'maturing_within' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $query = SavingsPlan::with('user:id,username,first_name,last_name,email');

        if (!empty($data['type'])) {
            $query->where('type', $data['type']);
        }

        $query->where('status', $data['status'] ?? 'active');

        if (!empty($data['search'])) {
            $search = trim($data['search']);
            $query->whereHas('user', fn ($q) => $q->where('username', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%"));
        }

        if (!empty($data['maturing_within'])) {
            $query->where('type', 'fixed')
                ->whereBetween('maturity_date', [now()->toDateString(), now()->addDays((int) $data['maturing_within'])->toDateString()])
                ->orderBy('maturity_date');
        } else {
            $query->orderByDesc('id');
        }

        return response()->json(['plans' => $query->paginate(25)]);
    }

    public function movements(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([SavingsMovement::RESERVED, SavingsMovement::COMPLETED, SavingsMovement::REVERSED, SavingsMovement::REVIEW])],
        ]);

        $query = SavingsMovement::with(['user:id,username,first_name,last_name,email', 'plan:id,title,type,status'])
            ->orderByDesc('id');

        if (!empty($data['status'])) {
            $query->where('status', $data['status']);
        }

        return response()->json(['movements' => $query->paginate(25)]);
    }
}
