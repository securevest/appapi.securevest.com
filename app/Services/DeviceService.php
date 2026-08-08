<?php

namespace App\Services;

use App\Models\Device;
use Illuminate\Http\Request;

class DeviceService
{
    /**
     * Create or update a device record for this user. Device data is now
     * mandatory at the validation layer, so this always receives real data —
     * this method no longer needs a "missing device" fallback path.
     */
    public static function upsert(int $userId, array $deviceData, Request $request): Device
    {
        return Device::updateOrCreate(
            [
                'user_id' => $userId,
                'device_id' => $deviceData['device_id'],
            ],
            [
                'platform' => $deviceData['platform'],
                'device_model' => $deviceData['device_model'],
                'os_version' => $deviceData['os_version'],
                'app_version' => $deviceData['app_version'],
                'push_token' => $deviceData['push_token'] ?? null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'last_used_at' => now(),
            ]
        );
    }
}