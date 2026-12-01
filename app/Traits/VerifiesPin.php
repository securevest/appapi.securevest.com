<?php

namespace App\Traits;

use App\Models\User;
use App\Services\PinGuard;
use Illuminate\Validation\ValidationException;

/**
 * PIN check for controllers that take a PIN with the request (savings and
 * others). It uses PinGuard, the same check as transfers and pin/verify, so
 * wrong PINs anywhere count towards one lockout, and a lockout is recorded
 * as a security event.
 */
trait VerifiesPin
{
    /** @throws ValidationException */
    protected function verifyPin(User $user, ?string $pin): void
    {
        if ($pin === null || $pin === '') {
            throw ValidationException::withMessages([
                'pin' => ['Your transaction PIN is required.'],
            ]);
        }

        app(PinGuard::class)->check($user, $pin, request());
    }
}
