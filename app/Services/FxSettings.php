<?php

namespace App\Services;

use App\Models\FxSetting;
use Illuminate\Support\Facades\Cache;

/**
 * Dollar rates and limits set by finance, cached until changed.
 */
class FxSettings
{
    private const CACHE_KEY = 'fx_settings:v1';

    /** Rates are never trusted for longer than this, whatever the setting says. */
    public const MAX_RATE_AGE_HOURS = 24;

    public const DEFAULTS = [
        'usd_buy_rate' => 0.0,
        'usd_sell_rate' => 0.0,
        'usd_cost_rate' => 0.0, // what SecureVest pays for $1; for profit only, never shown to customers
        'max_usd_balance' => 0.0,
        'min_conversion_usd' => 1.0,
        'max_rate_age_hours' => 24.0,
    ];

    /** @return array<string, float> */
    public function all(): array
    {
        return $this->load()['values'];
    }

    public function get(string $key): float
    {
        return $this->all()[$key] ?? (self::DEFAULTS[$key] ?? 0.0);
    }

    /** The setting, never more than MAX_RATE_AGE_HOURS. */
    public function maxRateAgeHours(): int
    {
        return min(self::MAX_RATE_AGE_HOURS, max(1, (int) $this->get('max_rate_age_hours')));
    }

    /** Unix time of the OLDER of the two rate updates (0 if unknown). */
    public function ratesUpdatedAt(): int
    {
        return $this->load()['rates_updated_at'];
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function load(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, function () {
            $rows = FxSetting::query()->get()->keyBy('key');
            $values = self::DEFAULTS;

            foreach ($rows as $key => $row) {
                $values[$key] = (float) $row->value;
            }

            $buy = $rows->get('usd_buy_rate')?->updated_at?->getTimestamp() ?? 0;
            $sell = $rows->get('usd_sell_rate')?->updated_at?->getTimestamp() ?? 0;

            return ['values' => $values, 'rates_updated_at' => (int) min($buy, $sell)];
        });
    }
}
