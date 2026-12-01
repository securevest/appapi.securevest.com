<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Which phone a request comes from, and whether it may move money.
 *
 * Each sign-in token is named after the phone's device_id, so the token
 * says which device record it belongs to.
 *
 * A phone that signed in for the first time on a verified account (Tier 1+)
 * is not trusted until the customer passes a selfie check on it. Tier 0
 * accounts have no BVN photo to match and cannot move money, so they are
 * never asked.
 */
class DeviceTrust
{
    public function current(Request $request): ?Device
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $deviceId = $token instanceof PersonalAccessToken ? $token->name : null;

        if (!$user || !$deviceId || $deviceId === 'auth_token') {
            return null;
        }

        return Device::where('user_id', $user->id)->where('device_id', $deviceId)->first();
    }

    public function needsCheck(User $user, ?Device $device): bool
    {
        return $device !== null && (int) $user->tier >= 1 && !$device->is_trusted;
    }

    public function trust(Device $device): void
    {
        if (!$device->is_trusted) {
            $device->forceFill(['is_trusted' => true])->save();
        }
    }
}
