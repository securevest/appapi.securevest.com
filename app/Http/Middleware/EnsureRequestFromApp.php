<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRequestFromApp
{
    private const ALLOWED_PLATFORMS = ['ios', 'android'];

    public function handle(Request $request, Closure $next): Response
    {
        $platform = $request->header('X-Client-Platform');
        $appSecret = $request->header('X-App-Secret');

        if (!in_array($platform, self::ALLOWED_PLATFORMS, true)) {
            return response()->json([
                'message' => 'This request could not be processed.',
            ], 403);
        }

        if ($appSecret !== config('app.mobile_app_secret')) {
            return response()->json([
                'message' => 'This request could not be processed.',
            ], 403);
        }

        return $next($request);
    }
}