<?php

namespace App\Services;

use App\Mail\OtpMail;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class OtpService
{
    private const CODE_LENGTH = 6;
    private const EXPIRY_MINUTES = 10;
    private const MAX_ATTEMPTS = 5;
    private const RESEND_COOLDOWN_SECONDS = 30;

    /**
     * Generate a new OTP, store its hash, and email it to the user.
     * Throws if called again before the resend cooldown has elapsed.
     */
    public function send(User $user, string $purpose): void
    {
        $this->guardResendCooldown($user);

        $code = (string) random_int(100000, 999999);

        Log::info("Sending OTP for user {$user->id}, purpose: {$purpose}, code: {$code}");

        $user->forceFill([
            'otp_code' => Hash::make($code),
            'otp_expires_at' => now()->addMinutes(self::EXPIRY_MINUTES),
            'otp_purpose' => $purpose,
            'otp_attempts' => 0,
        ])->save();

        try {
            Mail::to($user->email)->send(new OtpMail($code, $purpose));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Verify a submitted code against the stored OTP for the given purpose.
     * Increments attempts on failure and locks out after MAX_ATTEMPTS.
     */
    public function verify(User $user, string $code, string $purpose): void
    {
        if (
            !$user->otp_code ||
            $user->otp_purpose !== $purpose ||
            !$user->otp_expires_at
        ) {
            throw ValidationException::withMessages([
                'code' => ['No pending verification found. Please request a new code.'],
            ]);
        }

        if ($user->otp_attempts >= self::MAX_ATTEMPTS) {
            throw ValidationException::withMessages([
                'code' => ['Too many attempts. Please request a new code.'],
            ]);
        }

        if ($user->otp_expires_at->isPast()) {
            throw ValidationException::withMessages([
                'code' => ['This code has expired. Please request a new one.'],
            ]);
        }

        if (!Hash::check($code, $user->otp_code)) {
            $user->increment('otp_attempts'); // increment() bypasses $fillable already, this one was already safe
            throw ValidationException::withMessages([
                'code' => ['Incorrect otp.'],
            ]);
        }

        $user->forceFill([
            'otp_code' => null,
            'otp_expires_at' => null,
            'otp_purpose' => null,
            'otp_attempts' => 0,
        ])->save();

        match ($purpose) {
            'email_verification' => $user->forceFill(['email_verified_at' => now()])->save(),
            default => null,
        };
    }

    /**
     * Prevent resending within the cooldown window — mirrors the 30s
     * countdown already built into the Flutter OTP screens.
     */
    private function guardResendCooldown(User $user): void
    {
        if (!$user->otp_expires_at) {
            return; // no OTP sent yet — nothing to guard against
        }

        $sentAt = $user->otp_expires_at->subMinutes(self::EXPIRY_MINUTES);
        $secondsSinceSent = $sentAt->diffInSeconds(now());

        if ($secondsSinceSent < self::RESEND_COOLDOWN_SECONDS) {
            $wait = self::RESEND_COOLDOWN_SECONDS - $secondsSinceSent;

            throw ValidationException::withMessages([
                'code' => ["Please wait for few seconds before requesting."],
            ]);
        }
    }
}