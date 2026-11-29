<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Records security events for compliance to review (dashboard: Security events),
 * about customers (record) or admin accounts (recordAdmin).
 *
 * At most one event per account and type every 15 minutes, so a burst of
 * attempts shows as one item to review. Recording never breaks the request.
 */
class SecurityEvents
{
    private const COOLDOWN_MINUTES = 15;

    public static function record(
        User $user,
        string $type,
        string $description,
        ?Request $request = null,
        ?int $deviceId = null,
        bool $oncePerWindow = true,
    ): ?SecurityEvent {
        if ($oncePerWindow && !self::firstInWindow("user:{$type}:{$user->id}")) {
            return null;
        }

        return self::create([
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'type' => $type,
            'ip_address' => $request?->ip(),
            'description' => mb_substr($description, 0, 1000),
        ]);
    }

    public static function recordAdmin(
        Admin $admin,
        string $type,
        string $description,
        ?Request $request = null,
        bool $oncePerWindow = true,
    ): ?SecurityEvent {
        if ($oncePerWindow && !self::firstInWindow("admin:{$type}:{$admin->id}")) {
            return null;
        }

        return self::create([
            'admin_id' => $admin->id,
            'type' => $type,
            'ip_address' => $request?->ip(),
            'description' => mb_substr($description, 0, 1000),
        ]);
    }

    private static function firstInWindow(string $key): bool
    {
        return Cache::add("security_event:{$key}", 1, now()->addMinutes(self::COOLDOWN_MINUTES));
    }

    private static function create(array $attributes): ?SecurityEvent
    {
        try {
            return SecurityEvent::create($attributes);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}
