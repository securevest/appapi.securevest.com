<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency for money-moving endpoints.
 *
 * Fixes vs. previous version:
 *  - Atomic: a cache lock stops two simultaneous requests with the same key
 *    from both executing (the old has()/put() check-then-act was racy).
 *  - Key reuse with a different payload or endpoint is rejected (422)
 *    instead of silently replaying an unrelated response.
 *  - Replays return the original status code and an Idempotent-Replayed header.
 *  - Key format is validated.
 *
 * Requires a cache driver that supports atomic locks (redis, database,
 * memcached, dynamodb, file). Do NOT use the "array" driver in production.
 */
class EnsureIdempotency
{
    private const TTL_SECONDS = 86400;   // remember successful results for 24h
    private const LOCK_SECONDS = 30;     // max time one request may hold the key

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('Idempotency-Key', '');

        if ($key === '' || strlen($key) > 100 || !preg_match('/^[A-Za-z0-9_\-]+$/', $key)) {
            Log::warning('Missing or invalid Idempotency-Key', [
                'user_id' => $request->user()?->id,
                'path' => $request->path(),
            ]);

            return response()->json([
                'message' => 'A valid Idempotency-Key header is required for this request.',
            ], 400);
        }

        $userId = $request->user()->id;
        $cacheKey = "idempotency:{$userId}:{$key}";

        // Fingerprint the request (never include the PIN in what we hash/store).
        $fingerprint = hash('sha256', implode('|', [
            $request->method(),
            $request->path(),
            json_encode($request->except(['pin'])),
        ]));

        $lock = Cache::lock("{$cacheKey}:lock", self::LOCK_SECONDS);

        if (!$lock->get()) {
            return response()->json([
                'message' => 'This request is already being processed.',
            ], 409);
        }

        try {
            $cached = Cache::get($cacheKey);

            if (is_array($cached)) {
                if (($cached['fingerprint'] ?? null) !== $fingerprint) {
                    return response()->json([
                        'message' => 'This Idempotency-Key has already been used for a different request.',
                    ], 422);
                }

                return response()
                    ->json($cached['body'], $cached['status'])
                    ->header('Idempotent-Replayed', 'true');
            }

            $response = $next($request);

            // Only cache successful responses — a failed attempt (validation
            // error, insufficient balance, etc.) stays retryable with the same key.
            if ($response->getStatusCode() < 300) {
                Cache::put($cacheKey, [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'body' => json_decode($response->getContent(), true),
                ], self::TTL_SECONDS);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}