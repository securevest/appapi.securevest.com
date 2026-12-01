<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Device;
use App\Services\ActivityLogger;
use App\Services\CustomerNotifier;
use App\Services\DeviceTrust;
use App\Support\DeviceName;
use Illuminate\Http\Request;

/**
 * The customer's Security Center.
 *
 *   GET  security                  status, devices and recent security activity
 *   POST security/sign-out-others  ends every session except this one
 */
class SecurityCenterController extends Controller
{
    /** Activity the customer should see here, with plain-English labels. */
    private const ACTIVITY = [
        'login' => 'Signed in',
        'new_device_login' => 'Signed in on a new device',
        'login_failed' => 'Wrong password entered',
        'login_blocked' => 'Sign-in blocked',
        'login_refused_locked' => 'Sign-in refused: account locked',
        'logout' => 'Signed out',
        'password_changed' => 'Password changed',
        'password_reset' => 'Password reset',
        'pin_created' => 'Transaction PIN created',
        'pin_changed' => 'Transaction PIN changed',
        'pin_locked_out' => 'PIN locked after wrong attempts',
        'account_locked' => 'Account locked',
        'account_unlocked' => 'Account unlocked',
        'signed_out_other_devices' => 'Signed out of other devices',
        'device_verified' => 'New device confirmed with a selfie',
    ];

    /** Warnings get a different look in the app. */
    private const WARNINGS = [
        'new_device_login', 'login_failed', 'login_blocked', 'login_refused_locked',
        'pin_locked_out', 'account_locked',
    ];

    public function show(Request $request)
    {
        $user = $request->user();

        $passwordChangedAt = ActivityLog::where('user_id', $user->id)
            ->whereIn('action', ['password_changed', 'password_reset'])
            ->latest('id')
            ->value('created_at');

        $devices = Device::where('user_id', $user->id)
            ->where(fn ($q) => $q->where('last_used_at', '>=', now()->subDays(90))->orWhereNull('last_used_at'))
            ->orderByDesc('last_used_at')
            ->limit(10)
            ->get()
            ->map(fn (Device $d) => [
                'id' => $d->id,
                'name' => DeviceName::for($d),
                'trusted' => (bool) $d->is_trusted,
                'platform' => $d->platform,
                'os_version' => $d->os_version,
                'app_version' => $d->app_version,
                'last_used_at' => $d->last_used_at?->toIso8601String(),
                'first_seen_at' => $d->created_at?->toIso8601String(),
            ]);

        $deviceNames = Device::where('user_id', $user->id)->get(['id', 'device_model', 'platform'])
            ->mapWithKeys(fn (Device $d) => [$d->id => DeviceName::for($d)]);
        $trust = app(DeviceTrust::class);

        $activity = ActivityLog::where('user_id', $user->id)
            ->whereIn('action', array_keys(self::ACTIVITY))
            ->latest('id')
            ->limit(20)
            ->get(['id', 'action', 'ip_address', 'device_id', 'created_at'])
            ->map(fn (ActivityLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'label' => self::ACTIVITY[$log->action] ?? $log->action,
                'warning' => in_array($log->action, self::WARNINGS, true),
                'device' => $log->device_id ? ($deviceNames[$log->device_id] ?? null) : null,
                'ip_address' => $log->ip_address,
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'pin_set' => (bool) $user->pin,
            'pin_set_at' => $user->pin_set_at?->toIso8601String(),
            'password_changed_at' => $passwordChangedAt ? \Illuminate\Support\Carbon::parse($passwordChangedAt)->toIso8601String() : null,
            'email_verified' => (bool) $user->email_verified_at,
            'tier' => (int) $user->tier,
            'active_sessions' => $user->tokens()->count(),
            'device_verification_required' => $trust->needsCheck($user, $trust->current($request)),
            'devices' => $devices,
            'activity' => $activity,
        ]);
    }

    public function signOutOthers(Request $request)
    {
        $user = $request->user();
        $currentId = $user->currentAccessToken()?->id;

        $revoked = $user->tokens()
            ->when($currentId, fn ($q) => $q->where('id', '!=', $currentId))
            ->delete();

        ActivityLogger::log(
            userId: $user->id,
            action: 'signed_out_other_devices',
            description: "Signed out of {$revoked} other session(s) from the Security Center",
            request: $request,
            metadata: ['revoked' => $revoked],
        );

        if ($revoked > 0) {
            CustomerNotifier::send($user->id, 'security', 'Signed out of other devices',
                "You signed out of {$revoked} other " . ($revoked === 1 ? 'session' : 'sessions') . '. If this was not you, change your password now.');
        }

        return response()->json([
            'message' => $revoked > 0
                ? "Signed out of {$revoked} other " . ($revoked === 1 ? 'device' : 'devices') . '.'
                : 'No other devices were signed in.',
            'revoked' => $revoked,
        ]);
    }
}
