<?php

namespace App\Services;

use App\Models\ReferralSetting;
use Illuminate\Support\Facades\Cache;

class ReferralSettingsService
{
    private const CACHE_TTL = 3600;

    public function get(string $key, float $default = 0): float
    {
        return (float) Cache::remember("referral_setting:{$key}", self::CACHE_TTL, function () use ($key, $default) {
            return ReferralSetting::where('key', $key)->value('value') ?? $default;
        });
    }

    public function all(): array
    {
        return ReferralSetting::orderBy('key')->get()->keyBy('key')->toArray();
    }

    public function set(string $key, string $value, ?int $adminId = null): ReferralSetting
    {
        $setting = ReferralSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_by' => $adminId]
        );

        Cache::forget("referral_setting:{$key}");

        return $setting;
    }
}