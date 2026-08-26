<?php

namespace App\Services;

use App\Models\SavingsSetting;
use Illuminate\Support\Facades\Cache;

class SavingsSettingsService
{
    private const CACHE_TTL = 3600; // 1 hour

    public function get(string $key, float $default = 0): float
    {
        return (float) Cache::remember("savings_setting:{$key}", self::CACHE_TTL, function () use ($key, $default) {
            return SavingsSetting::where('key', $key)->value('value') ?? $default;
        });
    }

    public function all(): array
    {
        return SavingsSetting::orderBy('key')->get()->keyBy('key')->toArray();
    }

    public function set(string $key, string $value, ?int $adminId = null): SavingsSetting
    {
        $setting = SavingsSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_by' => $adminId]
        );

        Cache::forget("savings_setting:{$key}");

        return $setting;
    }
}