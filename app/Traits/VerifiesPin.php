<?php

namespace App\Traits;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

trait VerifiesPin
{
    private const PIN_MAX_ATTEMPTS = 5;
    private const PIN_LOCKOUT_MINUTES = 15;

    /**
     * Verifies the submitted PIN against the user's stored PIN, with a
     * cache-based lockout after repeated failures. Throws a
     * ValidationException on any failure (wrong PIN, locked out, no PIN set).
     */
    protected function verifyPin(User $user, ?string $pin): void
    {
        if (!$pin) {
            throw ValidationException::withMessages([
                'pin' => ['Your transaction PIN is required.'],
            ]);
        }

        if (!$user->pin) {
            throw ValidationException::withMessages([
                'pin' => ['You have not set a transaction PIN yet.'],
            ]);
        }

        $lockoutKey = "pin_lockout_{$user->id}";

        if (cache()->has($lockoutKey)) {
            throw ValidationException::withMessages([
                'pin' => ['Too many incorrect attempts. Please try again in a few minutes.'],
            ]);
        }

        if (!Hash::check($pin, $user->pin)) {
            $attemptsKey = "pin_attempts_{$user->id}";
            $attempts = (int) cache()->get($attemptsKey, 0) + 1;

            if ($attempts >= self::PIN_MAX_ATTEMPTS) {
                cache()->put($lockoutKey, true, now()->addMinutes(self::PIN_LOCKOUT_MINUTES));
                cache()->forget($attemptsKey);

                throw ValidationException::withMessages([
                    'pin' => ['Too many incorrect attempts. Your PIN has been locked for ' . self::PIN_LOCKOUT_MINUTES . ' minutes.'],
                ]);
            }

            cache()->put($attemptsKey, $attempts, now()->addMinutes(self::PIN_LOCKOUT_MINUTES));

            $remaining = self::PIN_MAX_ATTEMPTS - $attempts;
            throw ValidationException::withMessages([
                'pin' => ["Incorrect PIN. {$remaining} attempt(s) remaining."],
            ]);
        }

        // Correct PIN — clear any prior failed-attempt tracking.
        cache()->forget("pin_attempts_{$user->id}");
    }
}