<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * The one transaction PIN check, used by PIN verification and transfers.
 * 5 wrong PINs locks the PIN for 15 minutes and raises a security event.
 *
 * The lockout expiry is stored as a plain Unix timestamp (int), never a
 * Carbon object: the cache is configured not to unserialize objects.
 */
class PinGuard
{
    public const MAX_ATTEMPTS = 5;
    public const LOCKOUT_MINUTES = 15;

    /** @throws ValidationException */
    public function check(User $user, string $pin, ?Request $request = null): void
    {
        if (!$user->pin) {
            throw ValidationException::withMessages(['pin' => ['No PIN has been set for this account.']]);
        }

        $lockoutKey = "pin_lockout_until_{$user->id}";
        $attemptsKey = "pin_attempts_{$user->id}";

        $lockedUntil = (int) cache()->get($lockoutKey, 0);

        if ($lockedUntil > now()->getTimestamp()) {
            $secondsLeft = $lockedUntil - now()->getTimestamp();

            throw ValidationException::withMessages(['pin' => ["Too many attempts. Try again in {$secondsLeft} seconds."]]);
        }

        if (Hash::check($pin, $user->pin)) {
            cache()->forget($attemptsKey);
            cache()->forget($lockoutKey);

            return;
        }

        $attempts = (int) cache()->get($attemptsKey, 0) + 1;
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
                subject: $user,
            );

            SecurityEvents::record(
                $user,
                'pin_locked',
                self::MAX_ATTEMPTS . ' incorrect transaction PINs in a row. PIN blocked for ' . self::LOCKOUT_MINUTES . ' minutes.',
                $request,
            );

            throw ValidationException::withMessages(['pin' => ['Too many attempts. Please try again in ' . self::LOCKOUT_MINUTES . ' minutes.']]);
        }

        $remaining = self::MAX_ATTEMPTS - $attempts;

        throw ValidationException::withMessages(['pin' => ["Incorrect PIN. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . ' left.']]);
    }
}