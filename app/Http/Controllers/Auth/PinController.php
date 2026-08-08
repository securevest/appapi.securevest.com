<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\CreatePinRequest;
use App\Http\Requests\Auth\VerifyPinRequest;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PinController extends Controller
{
    private const MAX_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;

    public function create(CreatePinRequest $request)
    {
        $user = $request->user();

        $isUpdate = (bool) $user->pin;

        $user->forceFill([
            'pin' => Hash::make($request->validated()['pin']),
            'pin_set_at' => now(),
        ])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: $isUpdate ? 'pin_updated' : 'pin_created',
            description: $isUpdate ? 'User updated their transaction PIN' : 'User set a transaction PIN',
            request: $request,
        );

        return response()->json([
            'message' => $isUpdate ? 'PIN updated successfully.' : 'PIN created successfully.',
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
        $lockedUntil = cache()->get($lockoutKey);

        if ($lockedUntil && now()->lessThan($lockedUntil)) {
            $secondsLeft = now()->diffInSeconds($lockedUntil);

            throw ValidationException::withMessages([
                'pin' => ["Too many attempts. Try again in {$secondsLeft} seconds."],
            ]);
        }

        if (!Hash::check($request->validated()['pin'], $user->pin)) {
            $attemptsKey = "pin_attempts_{$user->id}";
            $attempts = cache()->increment($attemptsKey);
            cache()->put($attemptsKey, $attempts, now()->addMinutes(self::LOCKOUT_MINUTES));

            ActivityLogger::log(
                userId: $user->id,
                action: 'pin_verify_failed',
                description: "Incorrect PIN attempt ({$attempts}/" . self::MAX_ATTEMPTS . ')',
                request: $request,
            );

            if ($attempts >= self::MAX_ATTEMPTS) {
                cache()->put($lockoutKey, now()->addMinutes(self::LOCKOUT_MINUTES), now()->addMinutes(self::LOCKOUT_MINUTES));
                cache()->forget($attemptsKey);

                throw ValidationException::withMessages([
                    'pin' => ['Too many attempts. Please try again in ' . self::LOCKOUT_MINUTES . ' minutes.'],
                ]);
            }

            $remaining = self::MAX_ATTEMPTS - $attempts;
            throw ValidationException::withMessages([
                'pin' => ["Incorrect PIN. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . ' left.'],
            ]);
        }

        // Success — clear any attempt counters
        cache()->forget("pin_attempts_{$user->id}");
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