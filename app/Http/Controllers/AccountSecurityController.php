<?php

namespace App\Http\Controllers;

use App\Http\Requests\Account\ChangePasswordRequest;
use App\Http\Requests\Account\ChangePinRequest;
use App\Services\ActivityLogger;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Security changes::
 *  - changePassword() enforces the password policy (Password::defaults) and
 *    rejects reusing the current password — AUTH-05.
 *  - changePin() rejects reusing the current PIN and clears any PIN lockout
 *    counters after a successful, OTP-verified change.
 */
class AccountSecurityController extends Controller
{
    public function __construct(private OtpService $otpService) {}

    public function requestPasswordChangeOtp(Request $request)
    {
        $user = $request->user();

        $this->otpService->send($user, 'password_change');

        ActivityLogger::log(
            userId: $user->id,
            action: 'password_change_otp_sent',
            description: 'OTP sent to confirm password change',
            request: $request,
        );

        return response()->json([
            'message' => 'A verification code has been sent to your email.',
        ]);
    }

    public function changePassword(ChangePasswordRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        // Enforce the password policy on top of ChangePasswordRequest's rules.
        $request->validate([
            'new_password' => ['required', 'string', 'max:128', Password::defaults()],
        ]);

        if (!Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Your current password is incorrect.'],
            ]);
        }

        if (Hash::check($data['new_password'], $user->password)) {
            throw ValidationException::withMessages([
                'new_password' => ['Your new password must be different from your current password.'],
            ]);
        }

        $this->otpService->verify($user, $data['code'], 'password_change');

        $user->forceFill(['password' => Hash::make($data['new_password'])])->save();

        // Revoke every other session — a password change forces re-login
        // everywhere except the current device.
        $currentTokenId = $user->currentAccessToken()?->id;
        $user->tokens()->where('id', '!=', $currentTokenId)->delete();

        ActivityLogger::log(
            userId: $user->id,
            action: 'password_changed',
            description: 'Password changed successfully',
            request: $request,
        );

        return response()->json(['message' => 'Password changed successfully.']);
    }

    public function requestPinChangeOtp(Request $request)
    {
        $user = $request->user();

        $this->otpService->send($user, 'pin_change');

        ActivityLogger::log(
            userId: $user->id,
            action: 'pin_change_otp_sent',
            description: 'OTP sent to confirm PIN change',
            request: $request,
        );

        return response()->json([
            'message' => 'A verification code has been sent to your email.',
        ]);
    }

    public function changePin(ChangePinRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        if ($user->pin && Hash::check($data['new_pin'], $user->pin)) {
            throw ValidationException::withMessages([
                'new_pin' => ['Your new PIN must be different from your current PIN.'],
            ]);
        }

        $this->otpService->verify($user, $data['code'], 'pin_change');

        $user->forceFill([
            'pin' => Hash::make($data['new_pin']),
            'pin_set_at' => now(),
        ])->save();

        // A verified change clears any lockout from earlier wrong attempts.
        cache()->forget("pin_attempts_{$user->id}");
        cache()->forget("pin_lockout_until_{$user->id}");

        ActivityLogger::log(
            userId: $user->id,
            action: 'pin_changed',
            description: 'Transaction PIN changed successfully',
            request: $request,
        );

        return response()->json(['message' => 'PIN changed successfully.']);
    }
}
