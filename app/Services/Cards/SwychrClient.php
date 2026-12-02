<?php

namespace App\Services\Cards;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Swychr (AccountPe) virtual card API.
 *
 * Money-moving calls (issueCard, fundCard, withdrawCard) return an 'outcome':
 *   'successful'  Swychr confirmed
 *   'failed'      Swychr clearly refused: nothing happened
 *   'unknown'     timeout, 5xx or an unreadable answer: it MAY have happened
 * They never throw.
 *
 * Logs never contain request bodies, card numbers, CVVs, ID numbers, personal
 * details or tokens: only the endpoint, the HTTP status and a redacted response.
 */
class SwychrClient
{
    private const SECRET_KEYS = [
        'encrypted_cardnumber', 'encrypted_cvv', 'card_number', 'cardnumber', 'cvv', 'pan', 'pin',
        'id_proof_no', 'id_proof_url_list', 'livelyness_img', 'bvn', 'nin', 'dob', 'mobile',
        'address', 'street', 'email', 'password', 'token', 'access_token',
    ];

    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('cards.swychr.base_url'), '/');
    }

    // ── Cardholder ───────────────────────────────────────────────────────────

    /**
     * Only real, verified details. The caller makes sure everything is present.
     *
     * @return array{success: bool, holder_id: ?string, message: ?string}
     */
    public function createCardholder(User $user, string $idImageUrl, string $selfieUrl): array
    {
        $billing = (array) $user->card_billing_address;

        $payload = array_filter([
            'email' => $user->email,
            'name' => trim($user->first_name . ' ' . $user->last_name),
            'dob' => $user->date_of_birth ? date('Y-m-d', strtotime((string) $user->date_of_birth)) : null,
            'mobile' => $this->localPhone((string) $user->phone_number),
            'mobile_code' => '+234',
            'gender' => ucfirst(strtolower((string) $user->gender)),
            'address' => $billing['address'] ?? null,
            'street' => $billing['address'] ?? null,
            'city' => $billing['city'] ?? null,
            'postal_code' => $billing['postal_code'] ?? null,
            'country' => 'Nigeria',
            'country_iso_code' => 'NG',
            'id_proof_type' => config('cards.id_types.' . $user->card_id_type),
            'id_proof_no' => $user->card_id_number,
            'id_proof_expiry_date' => $user->card_id_expiry?->format('Y-m-d'),
            'id_proof_url_list' => [$idImageUrl],
            'livelyness_img' => $selfieUrl,
        ], fn ($v) => $v !== null && $v !== '');

        $response = $this->call('create_full_user', $payload);

        $holderId = $response['data']['user_id'] ?? $response['data']['id'] ?? $response['user_id'] ?? $response['id'] ?? null;

        return [
            'success' => !empty($holderId),
            'holder_id' => $holderId ? (string) $holderId : null,
            'message' => $response['message'] ?? ($response['_error'] ?? null),
        ];
    }

    // ── Cards ────────────────────────────────────────────────────────────────

    public function issueCard(string $holderId, float $amount, string $cardType): array
    {
        $response = $cardType === 'VISA'
            ? $this->call('vcard_purchase_card', ['user_id' => $holderId, 'amount' => $amount])
            : $this->call('issue_lite_card', ['user_id' => $holderId, 'amount' => $amount, 'card_type' => 'MASTERCARD']);

        $card = is_array($response['card_list'] ?? null) ? $response['card_list'] : null;
        $outcome = $this->outcome($response, !empty($card['card_id']));

        return [
            'outcome' => $outcome,
            'card_id' => $card['card_id'] ?? null,
            'masked_pan' => $card['masked_pan'] ?? null,
            'expiry' => $card['expiry'] ?? null,
            'currency' => $card['currency'] ?? 'USD',
            'balance' => isset($card['balance']) ? (float) $card['balance'] : null,
            'status' => $card['status'] ?? 'Active',
            'message' => $response['message'] ?? ($response['_error'] ?? null),
            'raw' => $this->redact($response),
        ];
    }

    /** Includes the full card number and CVV: never log or store the result. */
    public function getCardDetails(string $cardId): array
    {
        $response = $this->call('get_virtual_card_details', [], 'card_id=' . urlencode($cardId));
        $card = is_array($response['card_list'] ?? null) ? $response['card_list'] : null;

        return [
            'success' => !empty($card['card_id']),
            'card_id' => $card['card_id'] ?? null,
            'masked_pan' => $card['masked_pan'] ?? null,
            'card_number' => $card['encrypted_cardnumber'] ?? null, // plain text despite the name
            'cvv' => $card['encrypted_cvv'] ?? null,                // plain text despite the name
            'expiry' => $card['expiry'] ?? null,
            'currency' => $card['currency'] ?? 'USD',
            'balance' => isset($card['balance']) ? (float) $card['balance'] : null,
            'cardholder' => $card['cardholder'] ?? null,
            'status' => $card['status'] ?? null,
        ];
    }

    /**
     * Only the card's balance, with a short wait. For showing cards; money
     * decisions use getCardDetails. Null when Swychr doesn't answer in time.
     */
    public function getCardBalance(string $cardId, int $timeoutSeconds = 4): ?float
    {
        $response = $this->call('get_virtual_card_details', [], 'card_id=' . urlencode($cardId), $timeoutSeconds);
        $card = is_array($response['card_list'] ?? null) ? $response['card_list'] : null;

        if (empty($card['card_id']) || !isset($card['balance']) || !is_numeric($card['balance'])) {
            return null;
        }

        return round((float) $card['balance'], 2);
    }

    public function getCardTransactions(string $cardId): array
    {
        $response = $this->call('get_card_transactions', [], 'card_id=' . urlencode($cardId));
        $http = (int) ($response['_http'] ?? 0);

        return [
            'success' => $http >= 200 && $http < 300,
            'transactions' => array_map(fn ($t) => [
                'id' => $t['id'] ?? null,
                'type' => $t['transactionType'] ?? null,
                'status' => $t['transactionStatus'] ?? null,
                'amount' => (float) ($t['transactionAmount'] ?? 0),
                'currency' => $t['currencyCode'] ?? 'USD',
                'description' => $t['description'] ?? null,
                'merchant' => $t['merchant']['merchantName'] ?? null,
                'merchant_city' => $t['merchant']['merchantCity'] ?? null,
                'merchant_country' => $t['merchant']['merchantCountry'] ?? null,
                'balance_after' => $t['balanceAfterTransaction'] ?? null,
                'created_at' => $t['created_at'] ?? null,
            ], is_array($response['transactions'] ?? null) ? $response['transactions'] : []),
        ];
    }

    public function freezeCard(string $cardId): bool
    {
        return $this->confirmed($this->call('freeze_card', ['card_id' => $cardId]), 'freeze');
    }

    public function unfreezeCard(string $cardId): bool
    {
        return $this->confirmed($this->call('unfreeze_card', ['card_id' => $cardId]), 'unfreeze');
    }

    public function terminateCard(string $cardId): bool
    {
        return $this->confirmed($this->call('block_card', ['card_id' => $cardId]), 'terminat');
    }

    public function fundCard(string $cardId, float $amount): array
    {
        return $this->moneyCall('recharge_vcard', $cardId, $amount);
    }

    public function withdrawCard(string $cardId, float $amount): array
    {
        return $this->moneyCall('withdraw_fund', $cardId, $amount);
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function moneyCall(string $endpoint, string $cardId, float $amount): array
    {
        $response = $this->call($endpoint, ['card_id' => $cardId, 'amount' => $amount]);
        $vcard = $response['vcard'] ?? null;
        $confirmed = is_array($vcard) && !empty($vcard) && (int) ($response['status'] ?? 0) !== 400;
        $outcome = $this->outcome($response, $confirmed);

        return [
            'outcome' => $outcome,
            'balance' => is_array($vcard) && isset($vcard['balance']) ? (float) $vcard['balance'] : null,
            'message' => $response['message'] ?? ($response['_error'] ?? null),
            'raw' => $this->redact($response),
        ];
    }

    /**
     * @param int|null $timeoutSeconds shorter wait for read-only calls a screen is waiting on
     * @return array JSON body plus '_http' (0 = no response) and '_error' on exceptions.
     */
    private function call(string $endpoint, array $body = [], ?string $query = null, ?int $timeoutSeconds = null): array
    {
        $url = "{$this->baseUrl}/{$endpoint}" . ($query ? "?{$query}" : '');

        try {
            $response = Http::withToken($this->token())
                ->acceptJson()
                ->connectTimeout(min(10, $timeoutSeconds ?? 10))
                ->timeout($timeoutSeconds ?? 45)
                ->post($url, $query ? [] : $body);
        } catch (ConnectionException $e) {
            Log::error("Swychr /{$endpoint}: no response", ['error' => $e->getMessage()]);

            return ['_http' => 0, '_error' => 'No response from the card provider.'];
        } catch (\Throwable $e) {
            Log::error("Swychr /{$endpoint}: exception", ['error' => $e->getMessage()]);

            return ['_http' => 0, '_error' => 'The card provider could not be reached.'];
        }

        $json = $response->json();
        $json = is_array($json) ? $json : ['_raw' => mb_substr($response->body(), 0, 300)];

        Log::info("Swychr /{$endpoint}", ['status' => $response->status(), 'response' => $this->redact($json)]);

        return $json + ['_http' => $response->status()];
    }

    /** 'successful' | 'failed' | 'unknown' for a money-moving call. */
    private function outcome(array $response, bool $confirmed): string
    {
        $http = (int) ($response['_http'] ?? 0);

        if ($confirmed && $http >= 200 && $http < 300) {
            return 'successful';
        }

        if ($http === 0 || $http >= 500 || $http === 408 || $http === 429) {
            return 'unknown';
        }

        if (($http >= 400 && $http < 500) || (int) ($response['status'] ?? 0) === 400) {
            return 'failed';
        }

        return 'unknown'; // 2xx without the expected data: can't tell
    }

    private function confirmed(array $response, string $word): bool
    {
        $http = (int) ($response['_http'] ?? 0);

        return $http >= 200 && $http < 300 && str_contains(strtolower((string) ($response['message'] ?? '')), $word);
    }

    private function token(): string
    {
        $key = 'swychr_token:securevest';
        $cached = Cache::get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::acceptJson()->connectTimeout(10)->timeout(30)->post("{$this->baseUrl}/admin/login", [
                'email' => config('cards.swychr.email'),
                'password' => config('cards.swychr.password'),
            ]);
        } catch (\Throwable $e) {
            Log::error('Swychr login failed', ['error' => $e->getMessage()]);

            return '';
        }

        $token = (string) ($response->json('token') ?? '');

        if ($token !== '') {
            Cache::put($key, $token, now()->addHours(23));
        } else {
            Log::error('Swychr login returned no token', ['status' => $response->status()]);
        }

        return $token;
    }

    private function redact(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }

    private function localPhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);

        if (str_starts_with($digits, '234')) {
            return substr($digits, 3);
        }

        return ltrim($digits, '0');
    }
}
