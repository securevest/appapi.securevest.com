<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountStatusLog;
use App\Models\Admin;
use App\Models\AmlAlert;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountLockService;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer look-up for every admin role.
 *
 * Risk ratings and AML alerts go only to compliance and super admin:
 * support and finance staff talk to customers, and knowing a customer
 * is under AML review is how tipping off happens.
 */
class AdminUserController extends Controller
{
    private const RISK_ROLES = ['super_admin', 'compliance'];

    public function __construct(private AccountLockService $accountLock) {}

    public function index(Request $request)
    {
        $seesRisk = $this->seesRisk($request);
        $query = User::query();

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('tier')) {
            $query->where('tier', $request->input('tier'));
        }

        // Filters on the rating that applies (override first, then calculated).
        if ($seesRisk && $request->filled('risk_level') && in_array($request->input('risk_level'), ['low', 'medium', 'high'], true)) {
            $query->whereRaw('COALESCE(risk_override_level, risk_level) = ?', [$request->input('risk_level')]);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('username', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('phone_number', 'like', "%{$search}%")
                  ->orWhere('vfd_account_number', $search);
            });
        }

        $users = $query->orderByDesc('created_at')->paginate(25);

        if ($seesRisk) {
            $users->getCollection()->each(fn (User $user) => $this->withRisk($user));
        }

        return response()->json($users);
    }

    public function show(Request $request, User $user)
    {
        $seesRisk = $this->seesRisk($request);

        $user->load(['virtualAccounts', 'devices']);

        if ($seesRisk) {
            $this->withRisk($user);
        }

        $history = AccountStatusLog::where('user_id', $user->id)->orderByDesc('id')->get();
        $emails = Admin::whereIn('id', $history->pluck('changed_by')->filter()->unique())->pluck('email', 'id');
        $history->each(fn ($log) => $log->setAttribute('changed_by_email', $emails[$log->changed_by] ?? null));

        $response = [
            'user' => $user,
            'recent_transactions' => Transaction::where('user_id', $user->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get(),
            'status_history' => $history,
            'test_mode' => $user->inTestMode(),
        ];

        if ($seesRisk) {
            $response['aml_alerts'] = AmlAlert::where('user_id', $user->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get();
        }

        return response()->json($response);
    }

    public function activityLogs(User $user)
    {
        $logs = $user->activityLogs()->orderByDesc('id')->paginate(50);

        return response()->json($logs);
    }

    public function suspend(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        if ($user->status === 'suspended') {
            throw ValidationException::withMessages(['reason' => ['This customer is already suspended.']]);
        }

        // Only compliance can change a deactivated account.
        if ($user->status === 'deactivated') {
            throw ValidationException::withMessages(['reason' => ['This account is deactivated. Only compliance can change it.']]);
        }

        $log = $this->manualStatusChange($user, 'suspended', $data['reason'], $request);

        return response()->json(['message' => 'Customer suspended.', 'log' => $log]);
    }

    public function unlock(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        if ($user->status === 'active') {
            throw ValidationException::withMessages(['reason' => ['This customer is already active.']]);
        }

        $log = $this->accountLock->unlock($user, $data['reason'], $request->user()->id);

        return response()->json(['message' => 'Customer reactivated.', 'log' => $log]);
    }

    public function deactivate(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        if ($user->status === 'deactivated') {
            throw ValidationException::withMessages(['reason' => ['This account is already deactivated.']]);
        }

        $log = $this->manualStatusChange($user, 'deactivated', $data['reason'], $request);

        return response()->json(['message' => 'Customer deactivated.', 'log' => $log]);
    }

    private function seesRisk(Request $request): bool
    {
        return in_array($request->user()?->role, self::RISK_ROLES, true);
    }

    /** Risk fields are hidden by default; only compliance and super admin see them. */
    private function withRisk(User $user): User
    {
        return $user->makeVisible(User::RISK_FIELDS)->append('effective_risk_level');
    }

    private function manualStatusChange(User $user, string $status, string $reason, Request $request): AccountStatusLog
    {
        $admin = $request->user();

        $log = DB::transaction(function () use ($user, $status, $reason, $admin) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill(['status' => $status])->save();

            if ($status !== 'active') {
                $locked->tokens()->delete();
            }

            return AccountStatusLog::create([
                'user_id' => $locked->id,
                'status' => $status,
                'reason' => $reason,
                'changed_by' => $admin->id,
                'is_system_generated' => false,
                'effective_at' => now(),
            ]);
        });

        ActivityLogger::log(
            userId: $user->id,
            action: "admin_{$status}_account",
            description: "Admin {$admin->email}: {$reason}",
            subject: $log,
        );

        return $log;
    }
}
