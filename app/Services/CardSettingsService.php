<?php

namespace App\Services;

use App\Models\CardSetting;
use Illuminate\Support\Facades\Cache;

class CardSettingsService
{
    private const CACHE_TTL = 3600;

    public function get(string $key, float $default = 0): float
    {
        return (float) Cache::remember("card_setting:{$key}", self::CACHE_TTL, function () use ($key, $default) {
            return CardSetting::where('key', $key)->value('value') ?? $default;
        });
    }

    public function all(): array
    {
        return CardSetting::orderBy('key')->get()->keyBy('key')->toArray();
    }

    public function set(string $key, string $value, ?int $adminId = null): CardSetting
    {
        $setting = CardSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_by' => $adminId]
        );

        Cache::forget("card_setting:{$key}");

        return $setting;
    }
}