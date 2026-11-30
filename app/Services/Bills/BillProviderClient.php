<?php

namespace App\Services\Bills;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Talks to the bill providers, the DuraPay way:
 *
 *   airtime      DataStation  POST {base}/topup/
 *   data         MostCheapest POST /api/data/
 *   electricity  MostCheapest POST /api/billpayment/   (check: GET /ajax/validate_meter_number/)
 *   cable TV     MostCheapest POST /api/cablesub/      (check: GET /ajax/validate_iuc/)
 *
 * Buying never throws. It returns:
 *   outcome   'successful' | 'failed' | 'unknown'
 *   message   string
 *   raw       the provider's answer
 *   reference the provider's id, when given
 *   cost      what the provider charged SecureVest, when given
 *   token     electricity only
 *
 * 'failed'  = the provider clearly refused, or the request never left our server -> safe to refund.
 * 'unknown' = timeout, 5xx, "processing" -> it MAY still be delivered -> never refunded automatically.
 */
class BillProviderClient
{
    private const NETWORK_IDS = ['MTN' => 1, 'GLO' => 2, '9MOBILE' => 3, 'AIRTEL' => 4];

    // ── Airtime (DataStation) ─────────────────────────────────────────────

    public function buyAirtime(string $network, string $phone, string $amount, string $reference, ?int $networkId = null): array
    {
        $id = $networkId ?? (self::NETWORK_IDS[DataPlanService::normaliseNetwork($network)] ?? null);

        if (!$id) {
            return $this->result('failed', "Unsupported network: {$network}", []);
        }

        return $this->send('airtime', $reference, fn () => Http::withHeaders($this->dataStationHeaders() + ['Idempotency-Key' => $reference])
            ->connectTimeout(10)
            ->timeout(45)
            ->post($this->dataStationUrl('/topup/'), [
                'network' => $id,
                'mobile_number' => $phone,
                'Ported_number' => true,
                'airtime_type' => 'VTU',
                'amount' => (float) $amount,
            ]));
    }

    // ── Data (MostCheapest) ───────────────────────────────────────────────

    public function buyData(string $network, string $phone, string $planCode, string $reference): array
    {
        $id = self::NETWORK_IDS[DataPlanService::normaliseNetwork($network)] ?? null;

        if (!$id) {
            return $this->result('failed', "Unsupported network: {$network}", []);
        }

        return $this->send('data', $reference, fn () => Http::withHeaders($this->mostCheapestHeaders() + ['Idempotency-Key' => $reference])
            ->connectTimeout(10)
            ->timeout(45)
            ->post($this->mostCheapestUrl('/api/data/'), [
                'network' => $id,
                'mobile_number' => $phone,
                'plan' => $planCode,
                'Ported_number' => true,
            ]));
    }

    // ── Electricity (MostCheapest) ────────────────────────────────────────

    /** @return array{valid: bool, name: ?string, address: ?string, message: string} */
    public function validateMeter(string $meter, string $discoName, string $meterType): array
    {
        try {
            $response = Http::withHeaders($this->mostCheapestHeaders())
                ->connectTimeout(10)
                ->timeout(20)
                ->get($this->mostCheapestUrl('/ajax/validate_meter_number/'), [
                    'meternumber' => $meter,
                    'disconame' => $discoName,
                    'mtype' => strtoupper($meterType),
                ]);
        } catch (\Throwable $e) {
            Log::warning('Meter check failed', ['error' => $e->getMessage()]);

            return ['valid' => false, 'name' => null, 'address' => null, 'message' => 'We could not check this meter number. Please try again.'];
        }

        return $this->identity($response, 'meter number');
    }

    public function buyElectricity(string|int $disco, string $amount, string $meter, string $meterType, string $phone, string $reference): array
    {
        $result = $this->send('electricity', $reference, fn () => Http::withHeaders($this->mostCheapestHeaders() + ['Idempotency-Key' => $reference])
            ->connectTimeout(10)
            ->timeout(90)
            ->post($this->mostCheapestUrl('/api/billpayment/'), [
                'disco_name' => is_numeric($disco) ? (int) $disco : $disco,
                'amount' => (float) $amount,
                'meter_number' => $meter,
                'Customer_Phone' => $phone,
                'MeterType' => strtoupper($meterType),
            ]));

        if ($result['outcome'] === 'successful') {
            $raw = $result['raw']['token'] ?? $result['raw']['purchased_code'] ?? null;
            $result['token'] = is_string($raw) ? (preg_replace('/^Token\s*:\s*/i', '', trim($raw)) ?: null) : null;
        }

        return $result;
    }

    // ── Cable TV (MostCheapest) ───────────────────────────────────────────

    /** @return array{valid: bool, name: ?string, address: ?string, message: string} */
    public function validateSmartCard(string $card, string $cableName): array
    {
        try {
            $response = Http::withHeaders($this->mostCheapestHeaders())
                ->connectTimeout(10)
                ->timeout(20)
                ->get($this->mostCheapestUrl('/ajax/validate_iuc/'), [
                    'smart_card_number' => $card,
                    'cablename' => strtoupper($cableName),
                ]);
        } catch (\Throwable $e) {
            Log::warning('Smart card check failed', ['error' => $e->getMessage()]);

            return ['valid' => false, 'name' => null, 'address' => null, 'message' => 'We could not check this smart card number. Please try again.'];
        }

        return $this->identity($response, 'smart card number');
    }

    public function buyCable(string $cableName, string $planCode, string $card, string $reference): array
    {
        return $this->send('cable', $reference, fn () => Http::withHeaders($this->mostCheapestHeaders() + ['Idempotency-Key' => $reference])
            ->connectTimeout(10)
            ->timeout(45)
            ->post($this->mostCheapestUrl('/api/cablesub/'), [
                'cablename' => strtoupper($cableName),
                'cableplan' => $planCode,
                'smart_card_number' => $card,
            ]));
    }

    // ── Shared ────────────────────────────────────────────────────────────

    private function send(string $what, string $reference, callable $call): array
    {
        try {
            /** @var Response $response */
            $response = $call();
        } catch (ConnectionException $e) {
            if ($this->neverSent($e->getMessage())) {
                Log::error("Bills {$what}: provider unreachable, order NOT sent", ['reference' => $reference, 'error' => $e->getMessage()]);

                return $this->result('failed', 'Provider unreachable', ['error' => $e->getMessage(), 'not_sent' => true]);
            }

            Log::critical("Bills {$what}: no answer from the provider, outcome unknown", ['reference' => $reference, 'error' => $e->getMessage()]);

            return $this->result('unknown', 'No answer from the provider', ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::critical("Bills {$what}: error, outcome unknown", ['reference' => $reference, 'error' => $e->getMessage()]);

            return $this->result('unknown', 'Unexpected provider error', ['error' => $e->getMessage()]);
        }

        $data = $response->json();
        $data = is_array($data) ? $data : ['raw' => mb_substr($response->body(), 0, 2000)];
        $status = strtolower((string) ($data['Status'] ?? $data['status'] ?? ''));

        Log::info("Bills {$what}: provider answered", ['reference' => $reference, 'http' => $response->status(), 'status' => $status]);

        if ($response->successful() && $status === 'successful') {
            $cost = $data['paid_amount'] ?? ($data['plan_amount'] ?? null);

            return $this->result(
                'successful',
                'Successful',
                $data,
                isset($data['ident']) ? (string) $data['ident'] : (isset($data['id']) ? (string) $data['id'] : null),
                is_numeric($cost) ? (float) $cost : null,
            );
        }

        $error = $data['error'] ?? ($data['message'] ?? ($data['api_response'] ?? 'The provider did not complete it'));

        if (is_array($error)) {
            $error = implode(' ', array_map(fn ($e) => is_array($e) ? implode(' ', $e) : (string) $e, $error));
        }

        // Only a clear refusal is a failure.
        if ($status === 'failed' || ($response->clientError() && !in_array($response->status(), [408, 429], true))) {
            return $this->result('failed', (string) $error, $data);
        }

        return $this->result('unknown', (string) $error, $data);
    }

    private function identity(Response $response, string $label): array
    {
        $data = $response->json();

        if ($response->failed() || !is_array($data) || $data === []) {
            return ['valid' => false, 'name' => null, 'address' => null, 'message' => "We could not check this {$label}. Please try again."];
        }

        if (($data['invalid'] ?? false) === true) {
            return ['valid' => false, 'name' => null, 'address' => null, 'message' => "Invalid {$label}."];
        }

        $name = $data['name'] ?? $data['customer_name'] ?? $data['fullname'] ?? null;

        if (!is_string($name) || trim($name) === '') {
            return ['valid' => false, 'name' => null, 'address' => null, 'message' => "Invalid {$label}."];
        }

        return [
            'valid' => true,
            'name' => trim($name),
            'address' => is_string($data['address'] ?? null) ? trim($data['address']) : null,
            'message' => 'OK',
        ];
    }

    /**
     * True only for errors before the request leaves our server: cURL 6 (host not
     * resolved), 7 (could not connect), 28 while connecting. A timeout waiting
     * for the answer is NOT included: the provider may have the order.
     */
    private function neverSent(string $error): bool
    {
        return str_contains($error, 'cURL error 6:')
            || str_contains($error, 'cURL error 7:')
            || (str_contains($error, 'cURL error 28:') && str_contains($error, 'Connection timed out'));
    }

    private function result(string $outcome, string $message, mixed $raw, ?string $reference = null, ?float $cost = null): array
    {
        return [
            'outcome' => $outcome,
            'message' => $message,
            'raw' => $raw,
            'reference' => $reference,
            'cost' => $cost,
            'token' => null,
        ];
    }

    private function dataStationUrl(string $path): string
    {
        $base = config('bills.datastation.base_url') ?: config('services.datastation.base_url') ?: 'https://datastationapi.com/api';

        return rtrim((string) $base, '/') . $path;
    }

    private function dataStationHeaders(): array
    {
        $token = config('bills.datastation.token') ?: config('services.datastation.token');

        return ['Authorization' => 'Token ' . $token, 'Accept' => 'application/json'];
    }

    private function mostCheapestUrl(string $path): string
    {
        return rtrim((string) config('bills.mostcheapest.base_url', 'https://mostcheapestdata.com'), '/') . $path;
    }

    private function mostCheapestHeaders(): array
    {
        return ['Authorization' => 'Token ' . config('bills.mostcheapest.key'), 'Accept' => 'application/json'];
    }
}
