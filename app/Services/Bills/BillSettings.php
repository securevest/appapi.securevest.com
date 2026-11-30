<?php

namespace App\Services\Bills;

use App\Models\BillSetting;
use Illuminate\Support\Facades\Cache;

/**
 * Bill settings set by finance (bill_settings), cached until changed.
 * If the table or a row is missing, falls back to config/bills.php.
 */
class BillSettings
{
    private const CACHE_KEY = 'bill_settings:v1';

    /** SecureVest's margin added to MostCheapest's price on every data plan, in Naira. */
    public function dataMarkup(): float
    {
        return max(0.0, $this->all()['data_markup'] ?? (float) config('bills.data.markup', 20));
    }

    /** @return array<string, float> */
    public function all(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $values = BillSetting::query()->pluck('value', 'key')->map(fn ($v) => (float) $v)->all();
        } catch (\Throwable) {
            return []; // before the migration: use config, don't cache
        }

        Cache::forever(self::CACHE_KEY, $values);

        return $values;
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
