<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\VerifyLoginOtpRequest;
use App\Mail\NewDeviceLoginMail;
use App\Models\Device;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ActivityLogger;
use App\Services\CustomerNotifier;
use App\Services\DeviceService;
use App\Services\OtpService;
use App\Services\SecurityEvents;
use App\Support\DeviceName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Customer sign-in: password, then an emailed code.
 *
 * Five wrong passwords block sign-in for 15 minutes, counted both for what
 * was typed and for the account (so switching between email and username
 * does not get round it). Unknown emails get the same block and message,
 * so the lock cannot be used to find out which emails have accounts.
 */
class AuthController extends Controller
{
    private const LOGIN_MAX_FAILURES = 5;
    private const LOGIN_LOCK_MINUTES = 15;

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

            // The phone used to sign up is the customer's own.
            $device->forceFill(['is_trusted' => true])->save();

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
        $identifier = trim($validated['identifier']);

        $user = User::where('email', $identifier)
            ->orWhere('username', $identifier)
            ->first();

        $keys = $this->loginKeys($identifier, $user);

        if ($secondsLeft = $this->loginLockedFor($keys)) {
            ActivityLogger::log(
                userId: $user?->id,
                action: 'login_refused_locked',
                description: 'Sign-in refused: too many incorrect passwords',
                request: $request,
                metadata: ['identifier' => $identifier],
            );

            throw ValidationException::withMessages(['identifier' => [$this->lockedMessage($secondsLeft)]]);
        }

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            ActivityLogger::log(
                userId: $user?->id,
                action: 'login_failed',
                description: 'Incorrect credentials',
                request: $request,
                metadata: ['identifier' => $identifier],
            );

            if ($this->countLoginFailure($keys)) {
                if ($user) {
                    SecurityEvents::record(
                        $user,
                        'login_locked',
                        self::LOGIN_MAX_FAILURES . ' incorrect passwords in a row. Sign-in blocked for ' . self::LOGIN_LOCK_MINUTES . ' minutes.',
                        $request,
                    );
                }

                throw ValidationException::withMessages(['identifier' => [$this->lockedMessage(self::LOGIN_LOCK_MINUTES * 60)]]);
            }

            throw ValidationException::withMessages([
                'identifier' => ['Incorrect email/username or password.'],
            ]);
        }

        $this->clearLoginFailures($keys);

        if ($user->status !== 'active') {
            ActivityLogger::log(
                userId: $user->id,
                action: 'login_blocked',
                description: "Login blocked — account status: {$user->status}",
                request: $request,
            );

            SecurityEvents::record(
                $user,
                'blocked_account_login',
                "Correct password entered for a {$user->status} account.",
                $request,
            );

            throw ValidationException::withMessages([
                'identifier' => ['This account is not active. Please contact support.'],
            ]);
        }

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

        // A new phone on a verified account must pass a selfie check before
        // it can move money (DeviceVerificationController). Tier 0 accounts
        // have no BVN photo to match and cannot move money anyway.
        // Test mode (testers while VFD is off) skips the selfie check.
        $needsCheck = $isNewDevice && (int) $user->tier >= 1 && !$user->inTestMode();

        if ($isNewDevice) {
            $device->forceFill(['is_trusted' => !$needsCheck])->save();
        }

        $deviceName = DeviceName::for($device);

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
                description: "Login from a new device: {$deviceName} ({$device->platform})",
                request: $request,
                deviceId: $device->id,
            );

            SecurityEvents::record(
                $user,
                'new_device_login',
                "Login from a new device: {$deviceName} ({$device->platform}) at IP {$request->ip()}",
                $request,
                $device->id,
                oncePerWindow: false,
            );

            try {
                Mail::to($user->email)->send(
                    new NewDeviceLoginMail(
                        user: $user,
                        deviceModel: $deviceName,
                        platform: $device->platform ?? 'unknown',
                        ipAddress: $request->ip(),
                        loginAt: now(),
                    )
                );
            } catch (\Throwable $e) {
                report($e);
            }

            CustomerNotifier::send($user->id, 'security', 'New device signed in',
                "Your account was signed in on a {$deviceName}. If this was not you, change your password now."
                . ($needsCheck ? ' That device cannot move money until a selfie check is passed on it.' : ''));
        }

        $tokenName = $validated['device_id'] ?? 'auth_token';
        $token = $user->createToken($tokenName)->plainTextToken;

        return response()->json([
            'message' => 'Login successful',
            'user' => $user,
            'token' => $token,
            'device_verification_required' => $needsCheck,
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
        $user = $request->user();

        return response()->json([
            'user' => $user,
            'test_mode' => $user->inTestMode(),
        ]);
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

        // Short-lived, single-use reset token proving this user just passed
        // OTP verification; NewPasswordScreen sends it instead of the OTP.
        $token = bin2hex(random_bytes(32));
        cache()->put("password_reset_token_{$user->id}", hash('sha256', $token), now()->addMinutes(10));

        return response()->json([
            'message' => 'Code verified.',
            'reset_token' => $token,
        ]);
    }

    // ------------------------------------------------------------------
    // Sign-in lock
    // ------------------------------------------------------------------

    /** @return array<int, array{0: string, 1: string}> [counter key, lock key] pairs */
    private function loginKeys(string $identifier, ?User $user): array
    {
        $id = hash('sha256', mb_strtolower($identifier));
        $keys = [["login_failures:id:{$id}", "login_locked:id:{$id}"]];

        if ($user) {
            $keys[] = ["login_failures:user:{$user->id}", "login_locked:user:{$user->id}"];
        }

        return $keys;
    }

    /** Seconds until sign-in is allowed again; 0 if not blocked. */
    private function loginLockedFor(array $keys): int
    {
        $now = now()->getTimestamp();
        $left = 0;

        foreach ($keys as [, $lock]) {
            $left = max($left, (int) cache()->get($lock, 0) - $now);
        }

        return max(0, $left);
    }

    /** Counts a wrong password. Returns true when this one triggered the block. */
    private function countLoginFailure(array $keys): bool
    {
        $ttl = now()->addMinutes(self::LOGIN_LOCK_MINUTES);
        $blocked = false;

        foreach ($keys as [$counter]) {
            $count = (int) cache()->get($counter, 0) + 1;
            cache()->put($counter, $count, $ttl);

            if ($count >= self::LOGIN_MAX_FAILURES) {
                $blocked = true;
            }
        }

        if ($blocked) {
            $until = $ttl->getTimestamp();

            foreach ($keys as [$counter, $lock]) {
                cache()->put($lock, $until, $ttl);
                cache()->forget($counter);
            }
        }

        return $blocked;
    }

    private function clearLoginFailures(array $keys): void
    {
        foreach ($keys as [$counter]) {
            cache()->forget($counter);
        }
    }

    private function lockedMessage(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return "Too many incorrect attempts. Please try again in {$minutes} minute" . ($minutes === 1 ? '' : 's') . ', or reset your password.';
    }
}
