<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Device;
use App\Services\ActivityLogger;
use App\Services\CustomerNotifier;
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
                'name' => self::deviceName($d),
                'platform' => $d->platform,
                'os_version' => $d->os_version,
                'app_version' => $d->app_version,
                'last_used_at' => $d->last_used_at?->toIso8601String(),
                'first_seen_at' => $d->created_at?->toIso8601String(),
            ]);

        $deviceNames = Device::where('user_id', $user->id)->pluck('device_model', 'id');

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
            'devices' => $devices,
            'activity' => $activity,
        ]);
    }

    /** Apple's model codes ("iPhone16,1") as the names people know. */
    private const IPHONES = [
        'iPhone12,1' => 'iPhone 11', 'iPhone12,3' => 'iPhone 11 Pro', 'iPhone12,5' => 'iPhone 11 Pro Max', 'iPhone12,8' => 'iPhone SE (2nd generation)',
        'iPhone13,1' => 'iPhone 12 mini', 'iPhone13,2' => 'iPhone 12', 'iPhone13,3' => 'iPhone 12 Pro', 'iPhone13,4' => 'iPhone 12 Pro Max',
        'iPhone14,2' => 'iPhone 13 Pro', 'iPhone14,3' => 'iPhone 13 Pro Max', 'iPhone14,4' => 'iPhone 13 mini', 'iPhone14,5' => 'iPhone 13',
        'iPhone14,6' => 'iPhone SE (3rd generation)', 'iPhone14,7' => 'iPhone 14', 'iPhone14,8' => 'iPhone 14 Plus',
        'iPhone15,2' => 'iPhone 14 Pro', 'iPhone15,3' => 'iPhone 14 Pro Max', 'iPhone15,4' => 'iPhone 15', 'iPhone15,5' => 'iPhone 15 Plus',
        'iPhone16,1' => 'iPhone 15 Pro', 'iPhone16,2' => 'iPhone 15 Pro Max',
        'iPhone17,1' => 'iPhone 16 Pro', 'iPhone17,2' => 'iPhone 16 Pro Max', 'iPhone17,3' => 'iPhone 16', 'iPhone17,4' => 'iPhone 16 Plus', 'iPhone17,5' => 'iPhone 16e',
        'iPhone18,1' => 'iPhone 17 Pro', 'iPhone18,2' => 'iPhone 17 Pro Max', 'iPhone18,3' => 'iPhone 17', 'iPhone18,4' => 'iPhone Air',
        'iPhone19,2' => 'iPhone 18 Pro',
    ];

    private static function deviceName(Device $device): string
    {
        $model = trim((string) $device->device_model);

        if ($model === '') {
            return match (strtolower((string) $device->platform)) {
                'ios' => 'iPhone',
                'android' => 'Android phone',
                default => 'Unknown device',
            };
        }

        if (isset(self::IPHONES[$model])) {
            return self::IPHONES[$model];
        }

        if (in_array($model, ['x86_64', 'arm64', 'i386'], true)) {
            return 'iPhone Simulator';
        }

        // A newer iPhone code not in the list yet.
        if (str_starts_with($model, 'iPhone') && str_contains($model, ',')) {
            return 'iPhone';
        }

        return $model;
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
