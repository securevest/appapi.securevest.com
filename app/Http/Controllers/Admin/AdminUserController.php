<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccountStatusLog;
use App\Models\AmlAlert;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountLockService;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminUserController extends Controller
{
    public function __construct(private AccountLockService $accountLock) {}

    public function index(Request $request)
    {
        $query = User::query();

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('tier')) {
            $query->where('tier', $request->input('tier'));
        }

        // Filters on the rating that applies (override first, then calculated).
        if ($request->filled('risk_level') && in_array($request->input('risk_level'), ['low', 'medium', 'high'], true)) {
            $query->whereRaw('COALESCE(risk_override_level, risk_level) = ?', [$request->input('risk_level')]);
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('username', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%");
            });
        }

        $users = $query->orderByDesc('created_at')->paginate(25);

        $users->getCollection()->each(fn (User $user) => $this->withRisk($user));

        return response()->json($users);
    }

    public function show(User $user)
    {
        $user->load(['virtualAccounts', 'devices']);

        return response()->json([
            'user' => $this->withRisk($user),
            'recent_transactions' => Transaction::where('user_id', $user->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get(),
            'status_history' => AccountStatusLog::where('user_id', $user->id)
                ->orderByDesc('id')
                ->get(),
            'aml_alerts' => AmlAlert::where('user_id', $user->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get(),
        ]);
    }

    public function activityLogs(User $user)
    {
        $logs = $user->activityLogs()->orderByDesc('id')->paginate(50);
        return response()->json($logs);
    }

    public function suspend(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        if ($user->status === 'suspended') {
            throw ValidationException::withMessages(['reason' => ['This user is already suspended.']]);
        }

        $log = $this->manualStatusChange($user, 'suspended', $data['reason'], $request);

        return response()->json(['message' => 'User suspended.', 'log' => $log]);
    }

    public function unlock(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        if ($user->status === 'active') {
            throw ValidationException::withMessages(['reason' => ['This user is already active.']]);
        }

        $log = $this->accountLock->unlock($user, $data['reason'], $request->user()->id);

        return response()->json(['message' => 'User reactivated.', 'log' => $log]);
    }

    public function deactivate(Request $request, User $user)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $log = $this->manualStatusChange($user, 'deactivated', $data['reason'], $request);

        return response()->json(['message' => 'User deactivated.', 'log' => $log]);
    }

    /**
     * Risk fields are hidden from the mobile app; admins see them.
     */
    private function withRisk(User $user): User
    {
        return $user->makeVisible(User::RISK_FIELDS)->append('effective_risk_level');
    }

    private function manualStatusChange(User $user, string $status, string $reason, Request $request): AccountStatusLog
    {
        $user->forceFill(['status' => $status])->save();

        if ($status !== 'active') {
            $user->tokens()->delete();
        }

        $log = AccountStatusLog::create([
            'user_id' => $user->id,
            'status' => $status,
            'reason' => $reason,
            'changed_by' => $request->user()->id,
            'is_system_generated' => false,
            'effective_at' => now(),
        ]);

        ActivityLogger::log(
            userId: $user->id,
            action: "admin_{$status}_account",
            description: "Admin {$request->user()->email}: {$reason}",
            subject: $log,
        );

        return $log;
    }
}