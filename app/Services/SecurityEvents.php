<?php

namespace App\Services;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Records customer security events for compliance to review
 * (dashboard: Security events).
 *
 * At most one event per customer and type every 15 minutes, so a burst of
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
        if ($oncePerWindow && !Cache::add("security_event:{$type}:{$user->id}", 1, now()->addMinutes(self::COOLDOWN_MINUTES))) {
            return null;
        }

        try {
            return SecurityEvent::create([
                'user_id' => $user->id,
                'device_id' => $deviceId,
                'type' => $type,
                'ip_address' => $request?->ip(),
                'description' => mb_substr($description, 0, 1000),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }
}