<?php

namespace App\Services\Vfd;

use App\Support\VfdTransferStatus;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SecureVest's direct connection to VFD (wallet API).
 *
 *   accountEnquiry()    live balance + IDs of one of OUR accounts
 *   resolveRecipient()  account name for any bank account (NIP lookup)
 *   intraTransfer()     VFD account -> VFD account
 *   interTransfer()     VFD account -> another bank
 *   transactionStatus() ask VFD what happened to a reference (TSQ)
 *
 * Rules:
 *   - NEVER throws. Every method returns an array.
 *   - Transfers return an outcome: successful | failed | pending | unknown.
 *     Callers treat pending and unknown the same: hold, don't refund, re-query.
 *   - The access token is never logged; account numbers are masked.
 */
class VfdClient
{
    public function configured(): bool
    {
        return (string) config('vfd.base_url') !== '' && (string) config('vfd.access_token') !== '';
    }

    public function bankCode(): string
    {
        return (string) config('vfd.bank_code', '999999');
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('vfd.base_url'), '/');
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

    // ─────────────────────────────────────────────────────────────────────
    // Account enquiry: live balance and IDs (our own accounts only)
    // ─────────────────────────────────────────────────────────────────────
    public function accountEnquiry(string $accountNumber): array
    {
        if (!$this->configured()) {
            return ['success' => false, 'message' => 'VFD is not configured.'];
        }

        try {
            $response = $this->http(20)->get($this->baseUrl() . '/account/enquiry', [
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

    // ─────────────────────────────────────────────────────────────────────
    // Recipient name lookup (any bank)
    // ─────────────────────────────────────────────────────────────────────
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

    // ─────────────────────────────────────────────────────────────────────
    // Intra transfer: VFD account -> VFD account.
    // $from and $to are successful accountEnquiry() results.
    // ─────────────────────────────────────────────────────────────────────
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

    // ─────────────────────────────────────────────────────────────────────
    // Inter transfer: VFD account -> another bank.
    // $from is a successful accountEnquiry() result; $toName from resolveRecipient().
    // ─────────────────────────────────────────────────────────────────────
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

    // ─────────────────────────────────────────────────────────────────────
    // Transaction status query (TSQ). "Not found" is never treated as failed
    // unless the caller explicitly asks for it.
    // ─────────────────────────────────────────────────────────────────────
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

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────
    private function send(array $payload, string $kind): array
    {
        if (!$this->configured()) {
            // Nothing was sent, so "failed" is accurate here.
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

        // A 5xx with a "failed" body is not trustworthy enough to refund on.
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