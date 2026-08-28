<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\VerifyLoginOtpRequest;
use App\Models\Device;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\DeviceService;
use App\Services\OtpService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{

    public function __construct(private OtpService $otpService) {}

    public function register(RegisterRequest $request)
    {
        $validated = $request->validated();

        $user = DB::transaction(function () use ($validated, $request) {
            $referrer = null;
            if (!empty($validated['referral_code'])) {
                $referrer = User::where('referral_code', $validated['referral_code'])->first();
            }

            $user = User::create([
                'first_name' => $validated['first_name'] ?? null,
                'last_name' => $validated['last_name'] ?? null,
                'username' => $validated['username'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'referred_by' => $referrer?->id,
            ]);

            $user->forceFill(['referral_code' => User::generateReferralCode($user->username)])->save();

            $device = DeviceService::upsert($user->id, $validated, $request);

            ActivityLogger::log(
                userId: $user->id,
                action: 'register',
                description: $referrer
                    ? "User registered via referral from {$referrer->username}"
                    : 'User registered',
                request: $request,
                deviceId: $device->id,
            );

            return $user;
        });

        $this->otpService->send($user, 'email_verification');

        $tokenName = $validated['device_id'] ?? 'auth_token';
        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'message' => 'Registration successful. Please verify your email.',
            'user' => $user,
            'token' => $token,
        ], 201);
    }

    public function login(LoginRequest $request)
    {
        $validated = $request->validated();

        $user = User::where('email', $validated['identifier'])
            ->orWhere('username', $validated['identifier'])
            ->first();

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            ActivityLogger::log(
                userId: $user?->id,
                action: 'login_failed',
                description: 'Incorrect credentials',
                request: $request,
                metadata: ['identifier' => $validated['identifier']],
            );

            throw ValidationException::withMessages([
                'identifier' => ['Incorrect email/username or password.'],
            ]);
        }

        if ($user->status !== 'active') {
            ActivityLogger::log(
                userId: $user->id,
                action: 'login_blocked',
                description: "Login blocked — account status: {$user->status}",
                request: $request,
            );

            throw ValidationException::withMessages([
                'identifier' => ['This account is not active. Please contact support.'],
            ]);
        }

        // if (!$user->email_verified_at) {
        //     throw ValidationException::withMessages([
        //         'identifier' => ['Please verify your email before logging in.'],
        //     ])->status(403);
        // }

        // Credentials confirmed — now require OTP before issuing a token.
        $this->otpService->send($user, 'login');

        ActivityLogger::log(
            userId: $user->id,
            action: 'login_otp_sent',
            description: 'Login OTP sent after successful password check',
            request: $request,
        );

        return response()->json([
            'message' => 'A verification code has been sent to your email.',
            'email' => $user->email,
        ]);
    }

    public function verifyLoginOtp(VerifyLoginOtpRequest $request)
    {
        $validated = $request->validated();
        $user = User::where('email', $validated['email'])->firstOrFail();

        $this->otpService->verify($user, $validated['code'], 'login');

        // Check BEFORE upsert — once upsert runs, this device is on file and
        // we'd never be able to tell it was new.
        $isNewDevice = !Device::where('user_id', $user->id)
            ->where('device_id', $validated['device_id'])
            ->exists();

        $device = DeviceService::upsert($user->id, $validated, $request);

        $user->forceFill(['last_login_at' => now()])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: 'login',
            description: 'User logged in',
            request: $request,
            deviceId: $device->id,
        );

        if ($isNewDevice) {
            ActivityLogger::log(
                userId: $user->id,
                action: 'new_device_login',
                description: "Login from a new device: {$device->device_model} ({$device->platform})",
                request: $request,
                deviceId: $device->id,
            );

            \App\Models\SecurityEvent::create([
                'user_id' => $user->id,
                'device_id' => $device->id,
                'type' => 'new_device_login',
                'ip_address' => $request->ip(),
                'description' => "Login from a new device: {$device->device_model} ({$device->platform}) at IP {$request->ip()}",
            ]);

            \Illuminate\Support\Facades\Mail::to($user->email)->send(
                new \App\Mail\NewDeviceLoginMail(
                    user: $user,
                    deviceModel: $device->device_model ?? 'Unknown device',
                    platform: $device->platform ?? 'unknown',
                    ipAddress: $request->ip(),
                    loginAt: now(),
                )
            );
        }

        $tokenName = $validated['device_id'] ?? 'auth_token';
        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'user' => $user,
            'token' => $token,
        ]);
    }

    public function logout(Request $request)
    {
        $user = $request->user();

        ActivityLogger::log(
            userId: $user->id,
            action: 'logout',
            description: 'User logged out',
            request: $request,
        );

        $user->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully']);
    }

    public function me(Request $request)
    {
        return response()->json(['user' => $request->user()]);
    }

    public function resendLoginOtp(Request $request)
    {
        $request->validate(['email' => ['required', 'email', 'exists:users,email']]);

        $user = User::where('email', $request->input('email'))->firstOrFail();

        if ($user->otp_purpose !== 'login') {
            throw ValidationException::withMessages([
                'email' => ['No pending login verification found. Please log in again.'],
            ]);
        }

        $this->otpService->send($user, 'login');

        ActivityLogger::log(
            userId: $user->id,
            action: 'login_otp_resent',
            description: 'Login OTP resent',
            request: $request,
        );

        return response()->json(['message' => 'A new verification code has been sent to your email.']);
    }

    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email', 'exists:users,email'],
            'code' => ['required', 'string', 'size:6'],
        ]);

        $user = User::where('email', $request->input('email'))->firstOrFail();

        // Consumes the OTP on success — clears otp_code/otp_purpose/etc.
        $this->otpService->verify($user, $request->input('code'), 'password_reset');

        // Issue a short-lived, single-use reset token proving this user just
        // passed OTP verification — this is what NewPasswordScreen will send
        // instead of the (now-consumed) OTP code.
        $token = bin2hex(random_bytes(32));
        cache()->put("password_reset_token_{$user->id}", hash('sha256', $token), now()->addMinutes(10));

        return response()->json([
            'message' => 'Code verified.',
            'reset_token' => $token,
        ]);
    }

}