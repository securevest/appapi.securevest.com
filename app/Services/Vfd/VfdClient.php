<?php

namespace App\Services\Vfd;

use App\Support\VfdTransferStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SecureVest's direct connection to VFD.
 *
 * Money:     accountEnquiry, resolveRecipient, intraTransfer, interTransfer, transactionStatus
 * Identity:  getClientByBvn, checkLiveness, matchImage, verifyNin,
 *            createIndividualAccount, updateClient
 *
 * Rules:
 *   - NEVER throws. Every method returns an array.
 *   - Transfers return an outcome: successful | failed | pending | unknown.
 *   - Never logs the access token, a full BVN or NIN, an image, or a full account number.
 */
class VfdClient
{
    public function configured(): bool
    {
        return (string) config('vfd.base_url') !== '' && (string) config('vfd.access_token') !== '';
    }

    public function kycConfigured(): bool
    {
        return $this->configured() && (string) config('vfd.kyc_url') !== '';
    }

    public function bankCode(): string
    {
        return (string) config('vfd.bank_code', '999999');
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('vfd.base_url'), '/');
    }

    private function kycUrl(): string
    {
        return rtrim((string) config('vfd.kyc_url'), '/');
    }

    private function http(int $timeout = 30): PendingRequest
    {
        return Http::withHeaders([
                'AccessToken' => (string) config('vfd.access_token'),
                'Accept' => 'application/json',
            ])
            ->connectTimeout(10)
            ->timeout($timeout);
    }

    // ═════════════════════════════════════════════════════════════════════
    // IDENTITY
    // ═════════════════════════════════════════════════════════════════════

    /**
     * BVN lookup: the identity VFD holds for this BVN.
     * success=false with a code: VFD refused (e.g. invalid BVN).
     * success=false without a code: VFD could not be reached.
     */
    public function getClientByBvn(string $bvn): array
    {
        if (!$this->configured()) {
            return ['success' => false, 'code' => null, 'message' => 'VFD is not configured.'];
        }

        try {
            $response = $this->http(30)->get($this->baseUrl() . '/client', ['bvn' => $bvn]);
        } catch (\Throwable $e) {
            Log::warning('VFD BVN lookup: request failed', ['bvn_last4' => substr($bvn, -4), 'error' => $e->getMessage()]);

            return ['success' => false, 'code' => null, 'message' => 'Could not reach the bank.'];
        }

        $json = $response->json();
        $status = is_array($json) ? ($json['status'] ?? null) : null;

        Log::info('VFD BVN lookup', ['bvn_last4' => substr($bvn, -4), 'http' => $response->status(), 'status' => $status]);

        if (!$response->successful() || $status !== '00' || !is_array($json['data'] ?? null)) {
            return [
                'success' => false,
                'code' => $status ? (string) $status : null,
                'message' => (is_array($json) ? ($json['message'] ?? null) : null) ?? 'BVN lookup failed.',
            ];
        }

        $d = $json['data'];

        return [
            'success' => true,
            'first_name' => $d['firstName'] ?? null,
            'middle_name' => $d['middleName'] ?? null,
            'last_name' => $d['lastName'] ?? null,
            'date_of_birth' => $d['dateOfBirth'] ?? null,
            'gender' => $d['gender'] ?? null,
            'phone' => $d['phoneNo'] ?? null,
        ];
    }

    /**
     * Liveness: probability (0-1) that the image is a live person.
     */
    public function checkLiveness(string $base64Image): array
    {
        if (!$this->configured()) {
            return ['success' => false, 'code' => null, 'message' => 'VFD is not configured.'];
        }

        try {
            $response = $this->http(60)->post($this->baseUrl() . '/checkliveness', ['base64Image' => $base64Image]);
        } catch (\Throwable $e) {
            Log::warning('VFD liveness: request failed', ['error' => $e->getMessage()]);

            return ['success' => false, 'code' => null, 'message' => 'Could not reach the bank.'];
        }

        $json = $response->json();
        $status = is_array($json) ? ($json['status'] ?? null) : null;
        $data = is_array($json) ? ($json['data'] ?? []) : [];

        Log::info('VFD liveness', ['http' => $response->status(), 'status' => $status, 'probability' => $data['probability'] ?? null]);

        if (!$response->successful() || $status !== '00' || !isset($data['probability']) || !is_numeric($data['probability'])) {
            return [
                'success' => false,
                'code' => $status ? (string) $status : null,
                'message' => (is_array($json) ? ($json['message'] ?? null) : null) ?? 'Liveness check failed.',
            ];
        }

        return [
            'success' => true,
            'probability' => (float) $data['probability'],
            'score' => isset($data['score']) && is_numeric($data['score']) ? (float) $data['score'] : null,
            'quality' => isset($data['quality']) && is_numeric($data['quality']) ? (float) $data['quality'] : null,
        ];
    }

    /**
     * Face match: does this image match the photo on the BVN record?
     */
    public function matchImage(string $base64Image, string $bvn): array
    {
        if (!$this->kycConfigured()) {
            return ['success' => false, 'code' => null, 'message' => 'VFD KYC is not configured.'];
        }

        try {
            $response = $this->http(60)->post($this->kycUrl() . '/image/match', [
                'base64Image' => $base64Image,
                'bvn' => $bvn,
            ]);
        } catch (\Throwable $e) {
            Log::warning('VFD face match: request failed', ['bvn_last4' => substr($bvn, -4), 'error' => $e->getMessage()]);

            return ['success' => false, 'code' => null, 'message' => 'Could not reach the bank.'];
        }

        $json = $response->json();
        $status = is_array($json) ? ($json['status'] ?? null) : null;
        $data = is_array($json) ? ($json['data'] ?? []) : [];

        Log::info('VFD face match', [
            'bvn_last4' => substr($bvn, -4),
            'http' => $response->status(),
            'status' => $status,
            'is_match' => $data['isMatch'] ?? null,
            'score' => $data['similarityScore'] ?? null,
        ]);

        if (!$response->successful() || $status !== '00' || !array_key_exists('isMatch', $data)) {
            return [
                'success' => false,
                'code' => $status ? (string) $status : null,
                'message' => (is_array($json) ? ($json['message'] ?? null) : null) ?? 'Face match failed.',
            ];
        }

        return [
            'success' => true,
            'is_match' => filter_var($data['isMatch'], FILTER_VALIDATE_BOOLEAN),
            'similarity_score' => isset($data['similarityScore']) && is_numeric($data['similarityScore']) ? (float) $data['similarityScore'] : null,
        ];
    }

    /**
     * NIN lookup (used at Tier 2).
     */
    public function verifyNin(string $nin): array
    {
        if (!$this->kycConfigured()) {
            return ['success' => false, 'code' => null, 'message' => 'VFD KYC is not configured.'];
        }

        try {
            $response = $this->http(30)->post($this->kycUrl() . '/verify/nin', ['idNumber' => $nin]);
        } catch (\Throwable $e) {
            Log::warning('VFD NIN lookup: request failed', ['nin_last4' => substr($nin, -4), 'error' => $e->getMessage()]);

            return ['success' => false, 'code' => null, 'message' => 'Could not reach the bank.'];
        }

        $json = $response->json();
        $status = is_array($json) ? ($json['status'] ?? null) : null;
        $data = is_array($json) ? ($json['data'] ?? []) : [];

        Log::info('VFD NIN lookup', ['nin_last4' => substr($nin, -4), 'http' => $response->status(), 'status' => $status, 'valid' => $data['valid'] ?? null]);

        if (!$response->successful() || $status !== '00') {
            return [
                'success' => false,
                'code' => $status ? (string) $status : null,
                'message' => (is_array($json) ? ($json['message'] ?? null) : null) ?? 'NIN lookup failed.',
            ];
        }

        return [
            'success' => true,
            'valid' => filter_var($data['valid'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'first_name' => $data['firstName'] ?? null,
            'middle_name' => $data['middleName'] ?? null,
            'last_name' => $data['lastName'] ?? null,
            'date_of_birth' => $data['dateOfBirth'] ?? null,
            'gender' => $data['gender'] ?? null,
        ];
    }

    /**
     * Opens a Tier 1 individual account from BVN + date of birth.
     * If VFD says the client already exists (01), asks for a new account
     * number tied to the existing client record.
     */
    public function createIndividualAccount(string $bvn, string $dateOfBirthYmd): array
    {
        if (!$this->configured()) {
            return ['success' => false, 'code' => null, 'message' => 'VFD is not configured.'];
        }

        try {
            $dob = \Carbon\Carbon::createFromFormat('!Y-m-d', $dateOfBirthYmd)->format('d-M-Y');
        } catch (\Throwable) {
            return ['success' => false, 'code' => null, 'message' => 'Invalid date of birth.'];
        }

        $url = $this->baseUrl() . '/client/tiers/individual?' . http_build_query(['bvn' => $bvn, 'dateOfBirth' => $dob]);

        try {
            $response = $this->http(60)->post($url);
        } catch (\Throwable $e) {
            // Never log $url: it contains the BVN.
            Log::warning('VFD create account: request failed', ['bvn_last4' => substr($bvn, -4), 'error' => $e->getMessage()]);

            return ['success' => false, 'code' => null, 'message' => 'Could not reach the bank.'];
        }

        $json = $response->json();
        $status = is_array($json) ? ($json['status'] ?? null) : null;
        $data = is_array($json) ? ($json['data'] ?? []) : [];

        Log::info('VFD create account', [
            'bvn_last4' => substr($bvn, -4),
            'http' => $response->status(),
            'status' => $status,
            'account_last4' => isset($data['accountNo']) ? substr((string) $data['accountNo'], -4) : null,
        ]);

        if ($response->successful() && $status === '00' && !empty($data['accountNo'])) {
            return [
                'success' => true,
                'account_number' => (string) $data['accountNo'],
                'account_name' => trim(($data['firstname'] ?? '') . ' ' . ($data['lastname'] ?? '')),
                'was_duplicate' => false,
            ];
        }

        if ($status === '01' && !empty($data['accountNo'])) {
            return $this->createDuplicateIndividualAccount((string) $data['accountNo']);
        }

        return [
            'success' => false,
            'code' => $status ? (string) $status : null,
            'message' => $this->detailedError(is_array($json) ? $json : []),
        ];
    }

    private function createDuplicateIndividualAccount(string $previousAccountNo): array
    {
        try {
            $response = $this->http(60)->post(
                $this->baseUrl() . '/client/tiers/individual?' . http_build_query(['previousAccountNo' => $previousAccountNo])
            );
        } catch (\Throwable $e) {
            Log::warning('VFD duplicate account: request failed', ['previous_last4' => substr($previousAccountNo, -4), 'error' => $e->getMessage()]);

            return ['success' => false, 'code' => null, 'message' => 'Could not reach the bank.'];
        }

        $json = $response->json();
        $status = is_array($json) ? ($json['status'] ?? null) : null;
        $data = is_array($json) ? ($json['data'] ?? []) : [];

        Log::info('VFD duplicate account', ['previous_last4' => substr($previousAccountNo, -4), 'status' => $status]);

        if (!$response->successful() || $status !== '00' || empty($data['accountNo'])) {
            return [
                'success' => false,
                'code' => $status ? (string) $status : null,
                'message' => (is_array($json) ? ($json['message'] ?? null) : null) ?? 'Failed to open the account.',
            ];
        }

        return [
            'success' => true,
            'account_number' => (string) $data['accountNo'],
            'account_name' => trim(($data['firstname'] ?? '') . ' ' . ($data['lastname'] ?? '')),
            'was_duplicate' => true,
        ];
    }

    /**
     * Tier upgrade: adds NIN (Tier 2) and address (Tier 3) to the VFD client.
     */
    public function updateClient(string $accountNo, array $fields): array
    {
        if (!$this->configured()) {
            return ['success' => false, 'code' => null, 'message' => 'VFD is not configured.'];
        }

        try {
            $response = $this->http(60)->post($this->baseUrl() . '/client/update', ['accountNo' => $accountNo] + $fields);
        } catch (\Throwable $e) {
            Log::warning('VFD client update: request failed', ['account' => $this->mask($accountNo), 'error' => $e->getMessage()]);

            return ['success' => false, 'code' => null, 'message' => 'Could not reach the bank.'];
        }

        $json = $response->json();
        $status = is_array($json) ? ($json['status'] ?? null) : null;

        Log::info('VFD client update', ['account' => $this->mask($accountNo), 'status' => $status, 'fields' => array_keys($fields)]);

        if (!$response->successful() || $status !== '00') {
            return [
                'success' => false,
                'code' => $status ? (string) $status : null,
                'message' => $this->detailedError(is_array($json) ? $json : []),
            ];
        }

        return ['success' => true, 'message' => $json['message'] ?? 'Updated.'];
    }

    // ═════════════════════════════════════════════════════════════════════
    // MONEY
    // ═════════════════════════════════════════════════════════════════════

    /** $timeout: seconds to wait for VFD (the home balance uses a short one). */
    public function accountEnquiry(string $accountNumber, int $timeout = 20): array
    {
        if (!$this->configured()) {
            return ['success' => false, 'message' => 'VFD is not configured.'];
        }

        try {
            $response = $this->http($timeout)->get($this->baseUrl() . '/account/enquiry', [
                'accountNumber' => $accountNumber,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('VFD account enquiry: connection error', [
                'account' => $this->mask($accountNumber),
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'message' => 'Could not reach the bank. Please try again.'];
        } catch (\Throwable $e) {
            Log::error('VFD account enquiry: exception', ['error' => $e->getMessage()]);

            return ['success' => false, 'message' => 'Could not fetch account details.'];
        }

        $json = $response->json();

        if (!$response->successful() || !is_array($json) || ($json['status'] ?? '') !== '00') {
            Log::warning('VFD account enquiry: not successful', [
                'account' => $this->mask($accountNumber),
                'http' => $response->status(),
                'status' => is_array($json) ? ($json['status'] ?? null) : null,
                'message' => is_array($json) ? ($json['message'] ?? null) : null,
            ]);

            return [
                'success' => false,
                'message' => (is_array($json) ? ($json['message'] ?? null) : null) ?? 'Could not fetch account details.',
            ];
        }

        $data = $json['data'] ?? [];
        $balance = $data['accountBalance'] ?? null;

        if (!is_numeric($balance) || empty($data['accountNo']) || empty($data['accountId']) || empty($data['clientId'])) {
            Log::error('VFD account enquiry: incomplete data', ['account' => $this->mask($accountNumber)]);

            return ['success' => false, 'message' => 'Bank returned incomplete account details.'];
        }

        return [
            'success' => true,
            'account_number' => (string) $data['accountNo'],
            'account_balance' => $this->money($balance),
            'account_id' => (string) $data['accountId'],
            'client' => (string) ($data['client'] ?? ''),
            'client_id' => (string) $data['clientId'],
            'product_name' => $data['savingsProductName'] ?? null,
        ];
    }

    public function resolveRecipient(string $accountNumber, string $bankCode): array
    {
        if (!$this->configured()) {
            return ['success' => false, 'message' => 'VFD is not configured.'];
        }

        $transferType = $bankCode === $this->bankCode() ? 'intra' : 'inter';

        try {
            $response = $this->http(20)->get($this->baseUrl() . '/transfer/recipient', [
                'accountNo' => $accountNumber,
                'bank' => $bankCode,
                'transfer_type' => $transferType,
            ]);
        } catch (\Throwable $e) {
            Log::warning('VFD resolve recipient: request failed', [
                'account' => $this->mask($accountNumber),
                'bank' => $bankCode,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'message' => 'Could not reach the bank. Please try again.'];
        }

        $json = $response->json();

        if (!$response->successful() || !is_array($json) || ($json['status'] ?? '') !== '00' || empty($json['data']['name'])) {
            Log::info('VFD resolve recipient: not resolved', [
                'account' => $this->mask($accountNumber),
                'bank' => $bankCode,
                'status' => is_array($json) ? ($json['status'] ?? null) : null,
            ]);

            return [
                'success' => false,
                'message' => (is_array($json) ? ($json['message'] ?? null) : null) ?? 'Could not resolve account. Please check the details.',
            ];
        }

        return [
            'success' => true,
            'account_name' => trim((string) $json['data']['name']),
            'account_number' => $accountNumber,
            'bank_code' => $bankCode,
        ];
    }

    public function intraTransfer(array $from, array $to, string $amount, string $reference, string $remark): array
    {
        $amount = $this->money($amount);

        if (bccomp($amount, '0', 2) <= 0) {
            return $this->transferResult('failed', null, 'Invalid amount', null, null, null, null);
        }

        if ($from['account_number'] === $to['account_number']) {
            return $this->transferResult('failed', null, 'Source and destination are the same', null, null, null, null);
        }

        return $this->send([
            'fromAccount' => $from['account_number'],
            'uniqueSenderAccountId' => '',
            'fromClientId' => $from['client_id'],
            'fromClient' => $from['client'],
            'fromSavingsId' => $from['account_id'],
            'fromBvn' => '',
            'toClientId' => $to['client_id'],
            'toClient' => $to['client'],
            'toSavingsId' => $to['account_id'],
            'toSession' => '',
            'toBvn' => '',
            'toAccount' => $to['account_number'],
            'toBank' => $this->bankCode(),
            'signature' => hash('sha512', $from['account_number'] . $to['account_number']),
            'amount' => $amount,
            'remark' => $this->remark($remark),
            'transferType' => 'intra',
            'reference' => $reference,
        ], 'intra');
    }

    public function interTransfer(array $from, string $toAccount, string $toBank, string $toName, string $amount, string $reference, string $remark): array
    {
        $amount = $this->money($amount);

        if (bccomp($amount, '0', 2) <= 0) {
            return $this->transferResult('failed', null, 'Invalid amount', null, null, null, null);
        }

        return $this->send([
            'fromAccount' => $from['account_number'],
            'uniqueSenderAccountId' => '',
            'fromClientId' => $from['client_id'],
            'fromClient' => $from['client'],
            'fromSavingsId' => $from['account_id'],
            'fromBvn' => '',
            'toClientId' => '',
            'toClient' => $toName,
            'toSavingsId' => '',
            'toSession' => '',
            'toBvn' => '',
            'toAccount' => $toAccount,
            'toBank' => $toBank,
            'signature' => hash('sha512', $from['account_number'] . $toAccount),
            'amount' => $amount,
            'remark' => $this->remark($remark),
            'transferType' => 'inter',
            'reference' => $reference,
        ], 'inter');
    }

    public function transactionStatus(string $reference, bool $notFoundMeansFailed = false): array
    {
        if (!$this->configured()) {
            return ['outcome' => 'unknown', 'code' => null, 'message' => 'VFD is not configured.', 'raw' => null];
        }

        try {
            $response = $this->http(20)->get($this->baseUrl() . '/transactions', [
                'reference' => $reference,
            ]);
        } catch (\Throwable $e) {
            Log::warning('VFD TSQ: request failed', ['reference' => $reference, 'error' => $e->getMessage()]);

            return ['outcome' => 'unknown', 'code' => null, 'message' => 'TSQ request failed', 'raw' => null];
        }

        $json = $response->json();

        Log::info('VFD TSQ: response', [
            'reference' => $reference,
            'http' => $response->status(),
            'status' => is_array($json) ? ($json['status'] ?? null) : null,
            'transaction_status' => is_array($json) ? ($json['data']['transactionStatus'] ?? null) : null,
        ]);

        if (!is_array($json)) {
            return ['outcome' => 'unknown', 'code' => null, 'message' => 'Unreadable TSQ response', 'raw' => $response->body()];
        }

        $apiStatus = (string) ($json['status'] ?? '');

        if ($apiStatus === '108') {
            return [
                'outcome' => $notFoundMeansFailed ? 'failed' : 'unknown',
                'code' => '108',
                'message' => 'No transaction found at VFD',
                'raw' => $json,
            ];
        }

        if (!$response->successful() || $apiStatus !== '00') {
            return ['outcome' => 'unknown', 'code' => $apiStatus ?: null, 'message' => $json['message'] ?? 'TSQ failed', 'raw' => $json];
        }

        $txnStatus = (string) ($json['data']['transactionStatus'] ?? '');
        $meta = VfdTransferStatus::describe($txnStatus);

        $outcome = match ($meta['category']) {
            VfdTransferStatus::SUCCESSFUL => 'successful',
            VfdTransferStatus::FAILED => 'failed',
            default => 'unknown',
        };

        return ['outcome' => $outcome, 'code' => $txnStatus ?: null, 'message' => $meta['description'], 'raw' => $json];
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════
    private function send(array $payload, string $kind): array
    {
        if (!$this->configured()) {
            return $this->transferResult('failed', null, 'VFD is not configured', null, null, null, null);
        }

        $reference = $payload['reference'];

        Log::info("VFD {$kind} transfer: request", [
            'reference' => $reference,
            'from' => $this->mask($payload['fromAccount']),
            'to' => $this->mask($payload['toAccount']),
            'bank' => $payload['toBank'],
            'amount' => $payload['amount'],
        ]);

        try {
            $response = $this->http(45)->post($this->baseUrl() . '/transfer', $payload);
        } catch (ConnectionException $e) {
            Log::critical("VFD {$kind} transfer: no response, outcome unknown", [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return $this->transferResult('unknown', null, 'No response from bank', null, null, null, null);
        } catch (\Throwable $e) {
            Log::critical("VFD {$kind} transfer: exception, outcome unknown", [
                'reference' => $reference,
                'error' => $e->getMessage(),
            ]);

            return $this->transferResult('unknown', null, 'Unexpected error', null, null, null, null);
        }

        $json = $response->json();

        Log::info("VFD {$kind} transfer: response", [
            'reference' => $reference,
            'http' => $response->status(),
            'status' => is_array($json) ? ($json['status'] ?? null) : null,
            'message' => is_array($json) ? ($json['message'] ?? null) : null,
        ]);

        if (!is_array($json)) {
            return $this->transferResult('unknown', null, 'Unreadable response from bank', null, null, null, $response->body());
        }

        $code = isset($json['status']) ? (string) $json['status'] : null;
        $meta = VfdTransferStatus::describe($code);

        $outcome = match ($meta['category']) {
            VfdTransferStatus::SUCCESSFUL => 'successful',
            VfdTransferStatus::FAILED => 'failed',
            VfdTransferStatus::PENDING => 'pending',
            default => 'unknown',
        };

        if ($outcome === 'failed' && $response->serverError()) {
            $outcome = 'unknown';
        }

        return $this->transferResult(
            $outcome,
            $code,
            $meta['description'],
            $json['message'] ?? null,
            $json['data']['reference'] ?? ($json['data']['txnId'] ?? null),
            $json['data']['sessionId'] ?? null,
            $json,
        );
    }

    /** VFD's diagnostic detail (bvnValidation, nameMatch, ...) instead of a generic message. */
    private function detailedError(array $json): string
    {
        $message = $json['message'] ?? 'Request failed.';
        $data = $json['data'] ?? null;

        if (!is_array($data)) {
            return $message;
        }

        $details = [];

        foreach (['bvnVerification' => 'BVN lookup', 'bvnValidation' => 'BVN validation', 'ninVerification' => 'NIN lookup', 'ninValidation' => 'NIN validation'] as $key => $label) {
            if (!empty($data[$key])) {
                $details[] = "{$label}: {$data[$key]}";
            }
        }

        if (isset($data['nameMatch'])) {
            $details[] = 'Name match: ' . (filter_var($data['nameMatch'], FILTER_VALIDATE_BOOLEAN) ? 'Yes' : 'No');
        }

        return $details ? $message . ' (' . implode('; ', $details) . ')' : $message;
    }

    private function transferResult(string $outcome, ?string $code, string $description, ?string $message, ?string $vfdReference, ?string $sessionId, mixed $raw): array
    {
        return [
            'outcome' => $outcome,
            'code' => $code,
            'description' => $description,
            'message' => $message,
            'vfd_reference' => $vfdReference,
            'session_id' => $sessionId,
            'raw' => $raw,
        ];
    }

    private function remark(string $remark): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $remark)) ?: 'Transfer', 0, 100);
    }

    private function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function mask(string $account): string
    {
        return strlen($account) > 4 ? str_repeat('*', strlen($account) - 4) . substr($account, -4) : $account;
    }
}
