<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\OtpService;
use Illuminate\Http\Request; // <- make sure this exact line is present
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    public function __construct(private OtpService $otpService) {}

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
            'code' => ['required', 'string', 'size:6'],
        ]);

        $user = User::where('email', $request->input('email'))->firstOrFail();

        $this->otpService->verify($user, $request->input('code'), 'password_reset');

        $token = bin2hex(random_bytes(32));
        cache()->put("password_reset_token_{$user->id}", hash('sha256', $token), now()->addMinutes(10));

        return response()->json([
            'message' => 'Code verified.',
            'reset_token' => $token,
        ]);
    }

    public function reset(ResetPasswordRequest $request)
    {
        $data = $request->validated();
        $user = User::where('email', $data['email'])->firstOrFail();

        $cacheKey = "password_reset_token_{$user->id}";
        $storedHash = cache()->get($cacheKey);

        if (!$storedHash || !hash_equals($storedHash, hash('sha256', $data['reset_token']))) {
            throw ValidationException::withMessages([
                'reset_token' => ['This reset session has expired. Please start again.'],
            ]);
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();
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