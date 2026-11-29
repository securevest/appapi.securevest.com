<?php

namespace App\Services\Vfd;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Banks customers can send to, with VFD's codes.
 *
 * Fetched from VFD's /bank endpoint and cached for a day. If VFD can't be
 * reached (or isn't switched on), the bundled list in
 * resources/data/vfd-banks.json is used.
 *
 * VFD's own code (999999) is left out: sending to a non-SecureVest VFD
 * account needs VFD's internal-transfer path, which isn't built yet.
 */
class VfdBankService
{
    private const CACHE_KEY = 'vfd:banks:v1';

    /** @return array<int, array{code: string, name: string}> */
    public function all(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && $cached) {
            return $cached;
        }

        $fetched = $this->fetch();

        if ($fetched) {
            Cache::put(self::CACHE_KEY, $fetched, now()->addDay());

            return $fetched;
        }

        // Fall back to the bundled list, and try VFD again within the hour.
        $bundled = $this->bundled();
        Cache::put(self::CACHE_KEY, $bundled, now()->addHour());

        return $bundled;
    }

    /** @return array{code: string, name: string}|null */
    public function find(string $code): ?array
    {
        $code = preg_replace('/\s+/', '', $code);

        foreach ($this->all() as $bank) {
            if ($bank['code'] === $code) {
                return $bank;
            }
        }

        return null;
    }

    private function fetch(): ?array
    {
        if (!config('vfd.enabled') || (string) config('vfd.access_token') === '') {
            return null;
        }

        try {
            $response = Http::withHeaders([
                'AccessToken' => (string) config('vfd.access_token'),
                'Accept' => 'application/json',
            ])->connectTimeout(10)->timeout(20)->get(rtrim((string) config('vfd.base_url'), '/') . '/bank');
        } catch (\Throwable $e) {
            Log::warning('VFD bank list: request failed', ['error' => $e->getMessage()]);

            return null;
        }

        $json = $response->json();
        $rows = is_array($json) ? ($json['data']['bank'] ?? $json['data'] ?? null) : null;

        if (!$response->successful() || !is_array($rows)) {
            Log::warning('VFD bank list: unexpected response', ['http' => $response->status()]);

            return null;
        }

        $banks = $this->normalise($rows);

        return count($banks) > 50 ? $banks : null; // a suspiciously short list isn't trusted
    }

    private function bundled(): array
    {
        $path = resource_path('data/vfd-banks.json');

        if (!is_file($path)) {
            Log::critical('VFD bank list: bundled file missing', ['path' => $path]);

            return [];
        }

        $json = json_decode((string) file_get_contents($path), true);

        return $this->normalise($json['banks'] ?? $json['data'] ?? []);
    }

    private function normalise(array $rows): array
    {
        $vfdOwn = (string) config('vfd.bank_code', '999999');
        $banks = [];

        foreach ($rows as $row) {
            $code = preg_replace('/\s+/', '', (string) ($row['code'] ?? ''));
            $name = trim((string) preg_replace('/\s+/', ' ', (string) ($row['name'] ?? '')));

            if (!preg_match('/^\d{6}$/', $code) || $name === '' || $code === $vfdOwn || isset($banks[$code])) {
                continue;
            }

            $banks[$code] = ['code' => $code, 'name' => $name];
        }

        $banks = array_values($banks);
        usort($banks, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $banks;
    }
}