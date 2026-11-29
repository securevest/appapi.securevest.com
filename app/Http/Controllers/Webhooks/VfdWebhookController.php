<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\VfdInwardCredit;
use App\Services\Vfd\VfdInwardCreditProcessor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST api/webhooks/vfd/inward-credit
 *
 * Called by VFD when money arrives in a customer's VFD account.
 *   - X-Signature must equal "<prefix> <secret>" exactly (and the IP must be
 *     allowed, if an allowlist is set). Failures are logged, not stored.
 *   - Genuine notifications are stored first (unique reference), then
 *     processed. Anything not credited now is retried by vfd:process-inward-credits.
 *   - Always 200 once stored, so VFD doesn't need to resend.
 */
class VfdWebhookController extends Controller
{
    public function inwardCredit(Request $request, VfdInwardCreditProcessor $processor)
    {
        $payload = $request->json()->all() ?: $request->all();
        $reference = trim((string) ($payload['reference'] ?? ''));

        if (!$this->allowedIp($request)) {
            Log::warning('VFD webhook: IP not allowed', ['ip' => $request->ip(), 'reference' => $reference]);

            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if (!$this->signatureValid($request)) {
            Log::warning('VFD webhook: invalid signature', ['ip' => $request->ip(), 'reference' => $reference]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $account = preg_replace('/\D/', '', (string) ($payload['account_number'] ?? ''));

        if ($reference === '' || strlen($reference) > 100 || $account === '') {
            Log::warning('VFD webhook: missing reference or account number', ['reference' => $reference]);

            return response()->json(['message' => 'reference and account_number are required.'], 422);
        }

        $amount = $payload['amount'] ?? null;
        $amount = is_numeric(str_replace(',', '', (string) $amount)) ? (float) str_replace(',', '', (string) $amount) : 0;

        try {
            $credit = VfdInwardCredit::create([
                'reference' => $reference,
                'session_id' => $this->clip($payload['session_id'] ?? null, 100),
                'account_number' => substr($account, 0, 20),
                'amount' => $amount,
                'originator_account_number' => $this->clip($payload['originator_account_number'] ?? null, 20),
                'originator_account_name' => $this->clip($payload['originator_account_name'] ?? null, 255),
                'originator_bank' => $this->clip($payload['originator_bank'] ?? null, 50),
                'originator_narration' => $this->clip($payload['originator_narration'] ?? null, 255),
                'vfd_timestamp' => $this->clip($payload['timestamp'] ?? null, 50),
                'payload' => $payload,
                'ip_address' => $request->ip(),
                'status' => VfdInwardCredit::RECEIVED,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // VFD resent a notification we already have: never credit twice.
            $existing = VfdInwardCredit::where('reference', $reference)->first();

            return response()->json(['message' => 'Already received.', 'status' => $existing?->status]);
        }

        try {
            $processor->process($credit);
        } catch (\Throwable $e) {
            // Stored safely; the scheduled job retries it.
            report($e);
        }

        return response()->json(['message' => 'Received.']);
    }

    private function signatureValid(Request $request): bool
    {
        $secret = (string) config('vfd.webhook_secret');

        if ($secret === '') {
            return false; // not configured: refuse everything
        }

        $expected = trim(trim((string) config('vfd.webhook_signature_prefix')) . ' ' . $secret);
        $given = trim((string) $request->header('X-Signature', ''));

        return $given !== '' && hash_equals($expected, $given);
    }

    private function allowedIp(Request $request): bool
    {
        $allowed = config('vfd.webhook_allowed_ips', []);

        return empty($allowed) || in_array($request->ip(), $allowed, true);
    }

    private function clip(mixed $value, int $max): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}