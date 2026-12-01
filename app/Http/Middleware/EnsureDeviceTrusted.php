<?php

namespace App\Http\Middleware;

use App\Services\DeviceTrust;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A new phone can look but not move money, or change the password or PIN,
 * until the customer passes the selfie check on it (POST device/verify-selfie).
 */
class EnsureDeviceTrusted
{
    public function __construct(private DeviceTrust $trust) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $this->trust->needsCheck($user, $this->trust->current($request))) {
            return response()->json([
                'message' => 'This is a new device. Take a quick selfie to confirm it is you before moving money.',
                'code' => 'device_verification_required',
            ], 423);
        }

        return $next($request);
    }
}
