<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\CreatePinRequest;
use App\Http\Requests\Auth\VerifyPinRequest;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Security changes:
 *  - create() only works when NO PIN exists yet. Previously it silently
 *    replaced an existing PIN with nothing but a login token, bypassing the
 *    OTP-protected account/pin/change flow (finding AUTHZ-08).
 *  - verify() stores the lockout expiry as a Unix timestamp (int) instead of
 *    a Carbon object. The cache doesn't unserialize objects, so the old code
 *    crashed with a 500 during a lockout (finding TXN-01b).
 *  - Lockout keys are shared with TransferController, so a lockout from
 *    either place applies to both.
 */
class PinController extends Controller
{
    private const MAX_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;

    public function create(CreatePinRequest $request)
    {
        $user = $request->user();

        if ($user->pin) {
            ActivityLogger::log(
                userId: $user->id,
                action: 'pin_create_blocked',
                description: 'Attempt to overwrite an existing PIN via pin/create was blocked',
                request: $request,
            );

            throw ValidationException::withMessages([
                'pin' => ['A PIN is already set on this account. Use "Change PIN" to update it.'],
            ]);
        }

        $user->forceFill([
            'pin' => Hash::make($request->validated()['pin']),
            'pin_set_at' => now(),
        ])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: 'pin_created',
            description: 'User set a transaction PIN',
            request: $request,
        );

        return response()->json([
            'message' => 'PIN created successfully.',
        ]);
    }

    public function verify(VerifyPinRequest $request)
    {
        $user = $request->user();

        if (!$user->pin) {
            throw ValidationException::withMessages([
                'pin' => ['No PIN has been set for this account.'],
            ]);
        }

        $lockoutKey = "pin_lockout_until_{$user->id}";
        $attemptsKey = "pin_attempts_{$user->id}";

        // Plain Unix timestamp (int) — never a Carbon object in the cache.
        $lockedUntil = (int) cache()->get($lockoutKey, 0);

        if ($lockedUntil > now()->getTimestamp()) {
            $secondsLeft = $lockedUntil - now()->getTimestamp();

            throw ValidationException::withMessages([
                'pin' => ["Too many attempts. Try again in {$secondsLeft} seconds."],
            ]);
        }

        if (!Hash::check($request->validated()['pin'], $user->pin)) {
            $attempts = cache()->increment($attemptsKey);
            cache()->put($attemptsKey, $attempts, now()->addMinutes(self::LOCKOUT_MINUTES));

            ActivityLogger::log(
                userId: $user->id,
                action: 'pin_verify_failed',
                description: "Incorrect PIN attempt ({$attempts}/" . self::MAX_ATTEMPTS . ')',
                request: $request,
            );

            if ($attempts >= self::MAX_ATTEMPTS) {
                cache()->put(
                    $lockoutKey,
                    now()->addMinutes(self::LOCKOUT_MINUTES)->getTimestamp(),
                    now()->addMinutes(self::LOCKOUT_MINUTES),
                );
                cache()->forget($attemptsKey);

                ActivityLogger::log(
                    userId: $user->id,
                    action: 'pin_locked_out',
                    description: 'Transaction PIN locked after too many failed attempts.',
                    request: $request,
                );

                throw ValidationException::withMessages([
                    'pin' => ['Too many attempts. Please try again in ' . self::LOCKOUT_MINUTES . ' minutes.'],
                ]);
            }

            $remaining = self::MAX_ATTEMPTS - $attempts;
            throw ValidationException::withMessages([
                'pin' => ["Incorrect PIN. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . ' left.'],
            ]);
        }

        // Success — clear any attempt counters.
        cache()->forget($attemptsKey);
        cache()->forget($lockoutKey);

        ActivityLogger::log(
            userId: $user->id,
            action: 'pin_verified',
            description: 'PIN verified successfully',
            request: $request,
        );

        return response()->json(['message' => 'PIN verified successfully.']);
    }
}
