<?php

namespace App\Services;

use App\Models\TierLimitSetting;
use Illuminate\Support\Facades\Cache;

/**
 * Daily limits and maximum balances per KYC tier, as set by admins in
 * Settings (tier_limit_settings), cached until changed.
 *
 * Defaults (if a row is missing) are the values agreed with VFD:
 *   daily   Tier 1 ₦50,000  | Tier 2 ₦200,000 | Tier 3 ₦1,000,000
 *   balance Tier 1 ₦300,000 | Tier 2 ₦500,000 | Tier 3 no cap
 * Tier 0 (not verified) can never move money.
 */
class TierLimits
{
    private const CACHE_KEY = 'tier_limits:v1';

    public const DEFAULTS = [
        'tier_1_daily_limit' => 50000.0,
        'tier_2_daily_limit' => 200000.0,
        'tier_3_daily_limit' => 1000000.0,
        'tier_1_max_balance' => 300000.0,
        'tier_2_max_balance' => 500000.0,
        'tier_3_max_balance' => 0.0, // 0 = no cap
    ];

    public const TIERS = [1, 2, 3];

    public function dailyLimit(int $tier): float
    {
        if (!in_array($tier, self::TIERS, true)) {
            return 0.0;
        }

        return $this->all()["tier_{$tier}_daily_limit"];
    }

    /** null = no cap. Tier 0 or an unknown tier = 0. */
    public function maxBalance(int $tier): ?float
    {
        if (!in_array($tier, self::TIERS, true)) {
            return 0.0;
        }

        $value = $this->all()["tier_{$tier}_max_balance"];

        // Only Tier 3 may be uncapped; 0 on a lower tier really means 0.
        return $tier === 3 && $value <= 0 ? null : $value;
    }

    /** @return array<int, array{tier: int, daily_limit: float, max_balance: float|null}> */
    public function table(): array
    {
        return array_map(fn (int $t) => [
            'tier' => $t,
            'daily_limit' => $this->dailyLimit($t),
            'max_balance' => $this->maxBalance($t),
        ], self::TIERS);
    }

    /** @return array<string, float> */
    public function all(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        $values = self::DEFAULTS;

        try {
            foreach (TierLimitSetting::query()->get() as $row) {
                if (array_key_exists($row->key, $values)) {
                    $values[$row->key] = (float) $row->value;
                }
            }
        } catch (\Throwable $e) {
            // Table not there yet (before the migration runs): use the
            // defaults, and don't cache them.
            report($e);

            return $values;
        }

        Cache::forever(self::CACHE_KEY, $values);

        return $values;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
