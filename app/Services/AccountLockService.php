<?php

namespace App\Services;

use App\Models\AccountStatusLog;
use App\Models\User;
use Illuminate\Http\Request;

class AccountLockService
{
    /**
     * Suspends a user's account, revokes all active sessions, and records
     * a full audit trail entry in account_status_logs — the single place
     * both automated system locks and (later) manual admin actions should
     * go through, so history is never fragmented across different tables.
     */
    public function lock(User $user, string $reason, ?Request $request = null): AccountStatusLog
    {
        $user->forceFill(['status' => 'suspended'])->save();
        $user->tokens()->delete();

        $log = AccountStatusLog::create([
            'user_id' => $user->id,
            'status' => 'suspended',
            'reason' => $reason,
            'is_system_generated' => true,
            'effective_at' => now(),
        ]);

        ActivityLogger::log(
            userId: $user->id,
            action: 'account_locked',
            description: $reason,
            request: $request,
            subject: $log,
        );

        report(new \RuntimeException("Account locked for user {$user->id}: {$reason}"));

        return $log;
    }

    /**
     * Reactivates a previously locked account. Intended for manual use
     * (an admin, after reviewing the flagged incident) — not called
     * anywhere automatically, since a system-detected integrity violation
     * should always require a human to actually resolve it first.
     */
    public function unlock(User $user, string $reason, ?int $changedByUserId = null): AccountStatusLog
    {
        $user->forceFill(['status' => 'active'])->save();

        $log = AccountStatusLog::create([
            'user_id' => $user->id,
            'status' => 'active',
            'reason' => $reason,
            'is_system_generated' => false,
            'changed_by' => $changedByUserId,
            'effective_at' => now(),
        ]);

        // Mark the most recent suspension entry as lifted, so the history
        // reads cleanly (suspended at X, lifted at Y) rather than just a
        // flat list of status changes with no linkage between them.
        AccountStatusLog::where('user_id', $user->id)
            ->where('status', 'suspended')
            ->whereNull('lifted_at')
            ->latest('id')
            ->first()
            ?->update(['lifted_at' => now()]);

        ActivityLogger::log(
            userId: $user->id,
            action: 'account_unlocked',
            description: $reason,
        );

        return $log;
    }
}