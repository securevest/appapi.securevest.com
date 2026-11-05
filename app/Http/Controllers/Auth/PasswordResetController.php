<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Security changes:
 *  - verifyOtp() no longer uses 'exists:users,email', which told an attacker
 *    whether an email is registered. Unknown emails get the same generic
 *    "invalid or expired code" answer as a wrong code.
 *  - reset() enforces the password policy (Password::defaults) — AUTH-05.
 *  - reset() no longer 404s for unknown emails (same generic message).
 */
class PasswordResetController extends Controller
{
    private const RESET_TOKEN_MINUTES = 10;

    public function __construct(private OtpService $otpService) {}

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'string', 'size:6'],
        ]);

        $user = User::where('email', strtolower($request->input('email')))->first();

        if (!$user) {
            throw ValidationException::withMessages([
                'code' => ['This code is invalid or has expired.'],
            ]);
        }

        // OtpService::verify() throws a ValidationException on a wrong,
        // expired or over-attempted code.
        $this->otpService->verify($user, $request->input('code'), 'password_reset');

        $token = bin2hex(random_bytes(32));
        cache()->put(
            "password_reset_token_{$user->id}",
            hash('sha256', $token),
            now()->addMinutes(self::RESET_TOKEN_MINUTES),
        );

        return response()->json([
            'message' => 'Code verified.',
            'reset_token' => $token,
        ]);
    }

    public function reset(ResetPasswordRequest $request)
    {
        $data = $request->validated();

        // Enforce the password policy on top of ResetPasswordRequest's rules.
        $request->validate([
            'password' => ['required', 'string', 'max:128', Password::defaults()],
        ]);

        $user = User::where('email', strtolower($data['email']))->first();
        $cacheKey = $user ? "password_reset_token_{$user->id}" : null;
        $storedHash = $cacheKey ? cache()->get($cacheKey) : null;

        if (!$user || !is_string($storedHash) || !hash_equals($storedHash, hash('sha256', (string) $data['reset_token']))) {
            throw ValidationException::withMessages([
                'reset_token' => ['This reset session has expired. Please start again.'],
            ]);
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();

        // Log out every device.
        $user->tokens()->delete();

        cache()->forget($cacheKey);

        ActivityLogger::log(
            userId: $user->id,
            action: 'password_reset',
            description: 'Password reset via forgot-password flow',
            request: $request,
        );

        return response()->json(['message' => 'Password reset successfully.']);
    }
}
