<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses money movement while the customer's wallet is frozen (it held more
 * than the VFD account). Viewing balances and history still works.
 */
class EnsureWalletNotFrozen
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->wallet_frozen_at !== null) {
            return response()->json([
                'message' => 'Your wallet is on hold while we confirm your balance with the bank. Please contact support.',
                'code' => 'wallet_frozen',
            ], 423);
        }

        return $next($request);
    }
}
