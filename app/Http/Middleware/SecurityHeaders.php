<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds standard security headers to every response and strips headers that
 * reveal the server stack.
 *
 * Fixes ZAP alerts:
 *  - 10035 Strict-Transport-Security Header Not Set
 *  - 10037 Server Leaks Information via "X-Powered-By"
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Remove PHP version disclosure (set by PHP itself, not Laravel).
        header_remove('X-Powered-By');
        $response->headers->remove('X-Powered-By');

        // Force HTTPS for a year, including subdomains.
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');

        // Generic hardening.
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        // API responses are JSON only: nothing should ever be rendered,
        // framed or cached by a browser or intermediary.
        if ($request->is('api/*')) {
            $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}