<?php

namespace App\Services;

use App\Models\TransferSetting;
use Illuminate\Support\Facades\Cache;

/**
 * Transfer charges set by finance on the dashboard, cached until changed.
 * Falls back to config/transfers.php if a row is missing.
 */
class TransferSettings
{
    private const CACHE_KEY = 'transfer_settings:v1';

    public const KEYS = ['securevest_fee', 'vfd_charge', 'stamp_duty', 'stamp_duty_threshold'];

    /** @return array<string, float> */
    public function all(): array
    {
        $values = Cache::rememberForever(self::CACHE_KEY, fn () => TransferSetting::query()
            ->pluck('value', 'key')
            ->map(fn ($v) => (float) $v)
            ->all());

        foreach (self::KEYS as $key) {
            $values[$key] ??= (float) config("transfers.{$key}", 0);
        }

        return $values;
    }

    public function get(string $key): float
    {
        return $this->all()[$key] ?? (float) config("transfers.{$key}", 0);
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}