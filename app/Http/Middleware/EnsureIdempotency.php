<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureIdempotency
{
    private const TTL_SECONDS = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');

        if (!$key) {
            Log::error("'An Idempotency-Key header is required for this request");
            return response()->json([
                'message' => 'An Idempotency-Key header is required for this request.',
            ], 400);
        }

        $cacheKey = "idempotency:{$request->user()->id}:{$key}";

        if (cache()->has($cacheKey)) {
            return response()->json(cache()->get($cacheKey), 200);
        }

        $response = $next($request);

        // Only cache successful responses — a failed attempt (validation
        // error, insufficient balance, etc.) should be retryable with the
        // same key, not permanently locked to that failure.
        if ($response->getStatusCode() < 300) {
            cache()->put($cacheKey, json_decode($response->getContent(), true), self::TTL_SECONDS);
        }

        return $response;
    }
}