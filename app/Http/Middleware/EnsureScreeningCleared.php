<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks money movement until the customer has passed Tier 1 KYC.
 *
 * Tier 1 and Tier 2 customers are verified automatically and can move money
 * straight away. Compliance screening (sanctions) applies only from Tier 3:
 * a Tier 3 customer must be cleared first. A rejected customer is blocked
 * at every tier. Test accounts skip screening.
 *
 * The messages never mention sanctions (no tipping off).
 */
class EnsureScreeningCleared
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('screening.enforce', true)) {
            return $next($request);
        }

        $user = $request->user();

        if (!$user) {
            return $next($request);
        }

        if (!$user->bvn_verified_at) {
            return response()->json([
                'message' => 'Please complete identity verification first.',
                'code' => 'kyc_required',
            ], 403);
        }

        if ($user->inTestMode()) {
            return $next($request);
        }

        $needsScreening = (int) $user->tier >= 3;

        return match ($user->screening_status) {
            'cleared' => $next($request),
            'rejected' => response()->json([
                'message' => "This action isn't available on your account. Please contact SecureVest support.",
                'code' => 'account_restricted',
            ], 403),
            default => !$needsScreening ? $next($request) : response()->json([
                'message' => "Your account is being reviewed by our compliance team. You'll be able to save and move money as soon as the review is complete.",
                'code' => 'screening_pending',
            ], 403),
        };
    }
}
