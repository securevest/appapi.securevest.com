<?php

namespace App\Services\Bills;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Data plans, fetched live from MostCheapest (GET /api/user/), priced at
 * cost + markup, cleaned up and cached. This is how DuraPay did it before
 * it moved to a file.
 *
 *   - Fetched at most every 5 minutes (bills.data.cache_seconds).
 *   - The last good list is kept, so if MostCheapest is down the app still
 *     has plans. Failing that, the backup file (bills.data.plans_file) is used.
 *   - /api/user/ also returns the account's PIN, password hash and API token.
 *     Only the "Dataplans" section is kept; the rest is dropped straight away
 *     and the response body is never logged.
 *
 * Optional per-plan overrides, in resources/data/data_plan_overrides.json,
 * keyed by plan id:
 *   { "101": { "selling_price": 650, "hidden": true, "name": "MTN Night Plan" } }
 *
 * Each plan: id, name, size, validity, validity_days, duration_group, price,
 * cost_price, network, category, description, provider, provider_plan_code.
 */
class DataPlanService
{
    public const PROVIDER = 'mostcheapest';

    private const CACHE_PREFIX = 'bills:data_plans:';
    private const LAST_GOOD_KEY = 'bills:data_plans:last_good';
    private const REFRESH_GUARD_KEY = 'bills:data_plans:refreshed_recently';
    private const NETWORKS = ['MTN', 'GLO', 'AIRTEL', '9MOBILE'];
    private const EXCLUDED_CATEGORIES = ['TALK MORE'];

    public function all(?string $network = null): array
    {
        $plans = $this->load();
        $network = self::normaliseNetwork($network);

        if ($network) {
            $plans = array_values(array_filter($plans, fn ($p) => $p['network'] === $network));
        }

        return $plans;
    }

    /**
     * One plan by its provider id. If it is not in the cached list (a plan the
     * provider just added), the list is fetched again, at most once a minute.
     */
    public function find(int $id): ?array
    {
        foreach ($this->load() as $plan) {
            if ($plan['id'] === $id) {
                return $plan;
            }
        }

        if (Cache::add(self::REFRESH_GUARD_KEY, 1, 60)) {
            $this->flush();

            foreach ($this->load() as $plan) {
                if ($plan['id'] === $id) {
                    return $plan;
                }
            }
        }

        return null;
    }

    /** Forget the cached list; the next request fetches it again. */
    public function flush(): void
    {
        Cache::forget($this->cacheKey());
    }

    /** Plans grouped for the app: Daily, Weekly, Monthly ... */
    public function grouped(?string $network = null): array
    {
        return collect($this->all($network))
            ->groupBy('duration_group')
            ->map(fn ($items, $group) => [
                'category' => $group,
                'bundles' => $items->sortBy('price')->values()->map(fn ($b) => [
                    'id' => $b['id'],
                    'name' => $b['name'],
                    'size' => $b['size'],
                    'validity' => $b['validity'],
                    'price' => $b['price'],
                    'network' => $b['network'],
                    'category' => $b['category'],
                    'description' => $b['description'],
                ])->all(),
            ])
            ->sortBy(fn ($group, $key) => self::durationSortOrder($key))
            ->values()
            ->all();
    }

    public static function normaliseNetwork(?string $network): ?string
    {
        $n = strtoupper(trim((string) $network));

        if ($n === '') {
            return null;
        }

        return match ($n) {
            'ETISALAT', 'MOBILE', '9MOBILE', 'T2' => '9MOBILE',
            default => $n,
        };
    }

    public static function durationSortOrder(string $group): int
    {
        return match ($group) {
            'Daily' => 1,
            '2-6 Days' => 2,
            'Weekly' => 3,
            '2 Weeks' => 4,
            'Monthly' => 5,
            'Broadband' => 6,
            '2 Months' => 7,
            '3 Months' => 8,
            '4 Months' => 9,
            'Yearly' => 10,
            default => 11,
        };
    }

    // ── Loading ───────────────────────────────────────────────────────────

    /** Changing the markup or the overrides file takes effect straight away. */
    private function cacheKey(): string
    {
        $overrides = $this->overridesPath();

        return self::CACHE_PREFIX . md5(implode('|', [
            (string) app(BillSettings::class)->dataMarkup(),
            (string) config('bills.data.unavailable_price'),
            $overrides,
            (string) @filemtime($overrides),
        ]));
    }

    private function load(): array
    {
        $cached = Cache::get($this->cacheKey());

        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        $section = $this->fetch();

        if ($section !== null) {
            $plans = $this->transform($section);

            if ($plans !== []) {
                Cache::put($this->cacheKey(), $plans, (int) config('bills.data.cache_seconds', 300));
                Cache::forever(self::LAST_GOOD_KEY, $section); // plans only, never account details

                return $plans;
            }
        }

        // MostCheapest down or empty: the last good list, then the backup file.
        // Kept for a minute so every request doesn't wait on a provider that is down.
        $lastGood = Cache::get(self::LAST_GOOD_KEY);
        $plans = $this->transform(is_array($lastGood) && $lastGood !== [] ? $lastGood : $this->backupFile());

        if ($plans !== []) {
            Cache::put($this->cacheKey(), $plans, 60);
        }

        return $plans;
    }

    /** The "Dataplans" section of /api/user/, or null. Nothing else is kept. */
    private function fetch(): ?array
    {
        try {
            $response = Http::withHeaders([
                'Authorization' => 'Token ' . config('bills.mostcheapest.key'),
                'Accept' => 'application/json',
            ])
                ->connectTimeout(10)
                ->timeout(15)
                ->get(rtrim((string) config('bills.mostcheapest.base_url', 'https://mostcheapestdata.com'), '/') . '/api/user/');
        } catch (\Throwable $e) {
            Log::error('MostCheapest plans fetch failed', ['error' => $e->getMessage()]);

            return null;
        }

        if ($response->failed()) {
            // Never log the body: it holds the account PIN, password hash and token.
            Log::error('MostCheapest plans fetch failed', ['status' => $response->status()]);

            return null;
        }

        $json = $response->json();
        $section = is_array($json) ? ($json['Dataplans'] ?? null) : null;
        unset($json, $response);

        if (!is_array($section) || $section === []) {
            Log::error('MostCheapest plans fetch returned no Dataplans section');

            return null;
        }

        return $section;
    }

    private function backupFile(): array
    {
        $path = (string) config('bills.data.plans_file', resource_path('data/data_plans.json'));

        if (!is_file($path)) {
            Log::error('No data plans: MostCheapest unreachable and no backup file', ['path' => $path]);

            return [];
        }

        $json = json_decode((string) file_get_contents($path), true);

        return is_array($json) ? (is_array($json['Dataplans'] ?? null) ? $json['Dataplans'] : $json) : [];
    }

    private function overridesPath(): string
    {
        return (string) config('bills.data.overrides_file', resource_path('data/data_plan_overrides.json'));
    }

    private function overrides(): array
    {
        $path = $this->overridesPath();

        if (!is_file($path)) {
            return [];
        }

        $json = json_decode((string) file_get_contents($path), true);

        if (!is_array($json)) {
            Log::error('Data plan overrides file is not valid JSON', ['path' => $path]);

            return [];
        }

        return $json;
    }

    // ── Transform ─────────────────────────────────────────────────────────

    private function transform(array $dataplans): array
    {
        // Set by finance in Settings (bill_settings).
        $markup = app(BillSettings::class)->dataMarkup();
        $unavailable = (float) config('bills.data.unavailable_price', 10000);

        $overrides = $this->overrides();
        $plans = [];
        $seen = [];

        foreach (self::NETWORKS as $network) {
            $list = $dataplans["{$network}_PLAN"]['ALL'] ?? [];

            if (!is_array($list)) {
                continue;
            }

            foreach ($list as $raw) {
                if (!is_array($raw)) {
                    continue;
                }

                $id = (int) ($raw['id'] ?? $raw['dataplan_id'] ?? 0);

                if (isset($overrides[(string) $id]) && is_array($overrides[(string) $id])) {
                    $raw = array_merge($raw, array_intersect_key($overrides[(string) $id], array_flip(['selling_price', 'hidden', 'name'])));
                }
                $cost = (float) ($raw['plan_amount'] ?? 0);

                if ($id <= 0 || isset($seen[$id])) {
                    continue;
                }

                if (!empty($raw['plan_disabled']) || !empty($raw['hidden']) || $cost <= 0) {
                    continue;
                }

                if ($unavailable > 0 && abs($cost - $unavailable) < 0.01) {
                    continue; // the provider's "switched off" price
                }

                $category = strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) ($raw['plan_type'] ?? ''))));

                if (in_array($category, self::EXCLUDED_CATEGORIES, true)) {
                    continue;
                }

                $seen[$id] = true;

                $rawValidity = trim((string) preg_replace('/\s+/', ' ', (string) ($raw['month_validate'] ?? '')));
                $days = $this->parseDays($rawValidity);
                $validity = $days !== null ? $this->daysLabel($days) : ($rawValidity ?: '—');
                $size = $this->formatSize((string) ($raw['plan'] ?? ''), $rawValidity);
                $netName = self::normaliseNetwork((string) ($raw['plan_network'] ?? $network)) ?? $network;

                $name = !empty($raw['name'])
                    ? trim((string) $raw['name'])
                    : trim($days !== null ? "{$netName} {$size} {$validity}" : "{$netName} {$size}");

                $price = isset($raw['selling_price']) && is_numeric($raw['selling_price']) && (float) $raw['selling_price'] > 0
                    ? round((float) $raw['selling_price'], 2)
                    : round($cost + $markup, 2);

                if ($price < $cost) {
                    Log::warning('Data plan selling price below cost; skipped', ['plan_id' => $id, 'price' => $price, 'cost' => $cost]);

                    continue;
                }

                $squash = fn ($s) => strtolower((string) preg_replace('/\s+/', '', $s));

                $plans[] = [
                    'id' => $id,
                    'name' => $name,
                    'size' => $size,
                    'validity' => $validity,
                    'validity_days' => $days,
                    'duration_group' => $this->durationGroup($days, $category, $rawValidity),
                    'price' => $price,
                    'cost_price' => round($cost, 2),
                    'network' => $netName,
                    'category' => $category,
                    'description' => ($rawValidity !== '' && $squash($rawValidity) !== $squash($validity)) ? $rawValidity : null,
                    'provider' => self::PROVIDER,
                    'provider_plan_code' => (string) $id,
                ];
            }
        }

        usort($plans, fn ($a, $b) => $a['price'] <=> $b['price']);

        return $plans;
    }

    /** "500.0MB" -> "500MB", "1000.0MB" -> "1GB". Talk-time plans ("0.0MB") -> "10 mins" or "Talk Time". */
    private function formatSize(string $raw, string $validityText): string
    {
        $trim = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

        if (preg_match('/^\s*([\d.]+)\s*Mbps\s*$/i', $raw, $m)) {
            return $trim((float) $m[1]) . 'Mbps';
        }

        if (!preg_match('/^\s*([\d.]+)\s*(MB|GB|TB)\s*$/i', $raw, $m)) {
            return trim($raw);
        }

        $value = (float) $m[1];
        $unit = strtoupper($m[2]);

        if ($value <= 0) {
            return preg_match('/(\d+)\s*min/i', $validityText, $mm) ? "{$mm[1]} mins" : 'Talk Time';
        }

        if ($unit === 'MB' && $value >= 1000) {
            $value /= 1000;
            $unit = 'GB';
        }

        return $trim($value) . $unit;
    }

    private function parseDays(string $text): ?int
    {
        $t = strtolower($text);

        if (preg_match('/(\d+)\s*-?\s*days?\b/', $t, $m)) {
            $d = (int) $m[1];

            return $d > 0 ? $d : null;
        }

        if (preg_match('/(\d+)\s*hrs?\b/', $t, $m)) {
            return max(1, (int) ceil(((int) $m[1]) / 24));
        }

        if (str_contains($t, 'year')) {
            return 365;
        }

        if (preg_match('/month|monhtly/', $t)) {
            return 30;
        }

        if (str_contains($t, 'week')) {
            return 7;
        }

        if (preg_match('/daily|\bday\b/', $t)) {
            return 1;
        }

        return null;
    }

    private function daysLabel(int $days): string
    {
        return $days === 1 ? '1 day' : "{$days} days";
    }

    private function durationGroup(?int $days, string $category, string $rawValidity): string
    {
        $c = strtolower($category);
        $v = strtolower($rawValidity);

        if ($c === 'broadband' || str_contains($v, 'broadband') || str_contains($v, 'mifi') || str_contains($v, 'unlimited') || str_contains($v, 'fup')) {
            return 'Broadband';
        }

        return match (true) {
            $days === null => 'Others',
            $days <= 1 => 'Daily',
            $days <= 6 => '2-6 Days',
            $days <= 13 => 'Weekly',
            $days <= 29 => '2 Weeks',
            $days <= 59 => 'Monthly',
            $days <= 89 => '2 Months',
            $days <= 119 => '3 Months',
            $days <= 364 => '4 Months',
            default => 'Yearly',
        };
    }
}
