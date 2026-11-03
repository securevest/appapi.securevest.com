<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Client filter: rejects traffic that doesn't look like it came from the
 * mobile app.
 *
 * NOTE: this is a noise filter, NOT a security control. The secret ships
 * inside the app binary and can be extracted. All real protection comes from
 * Sanctum auth, the transaction PIN, rate limits and server-side checks.
 *
 * Fixes vs. previous version:
 *  - Constant-time comparison (hash_equals) instead of !==.
 *  - Fails closed if MOBILE_APP_SECRET is not configured (previously an empty
 *    config value would have matched an empty/missing header).
 */
class EnsureRequestFromApp
{
    private const ALLOWED_PLATFORMS = ['ios', 'android'];

    public function handle(Request $request, Closure $next): Response
    {
        $platform = $request->header('X-Client-Platform');
        $appSecret = $request->header('X-App-Secret');
        $expected = (string) config('app.mobile_app_secret', '');

        if (!in_array($platform, self::ALLOWED_PLATFORMS, true)) {
            return $this->reject();
        }

        if ($expected === '' || !is_string($appSecret) || !hash_equals($expected, $appSecret)) {
            return $this->reject();
        }

        return $next($request);
    }

    private function reject(): Response
    {
        return response()->json([
            'message' => 'This request could not be processed.',
        ], 403);
    }
}