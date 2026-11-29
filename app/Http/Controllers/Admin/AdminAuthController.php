<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminLoginRequest;
use App\Models\Admin;
use App\Services\AdminAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin sign-in is two steps (fixes finding AUTH-07, no MFA):
 *
 *   1. POST admin/login          {email, password}
 *        -> emails a 6-digit code, returns { mfa_token }
 *   2. POST admin/login/verify   {mfa_token, code}
 *        -> returns the API token
 *
 * The code is valid for 10 minutes and is destroyed after 5 wrong attempts.
 * Admin API tokens expire after 8 hours.
 *
 * Every attempt, successful or not, is written to admin_audit_logs.
 * Logout is recorded by the LogAdminAction middleware.
 *
 * Only plain arrays/strings/ints go into the cache (no objects), because the
 * cache is configured not to unserialize objects.
 */
class AdminAuthController extends Controller
{
    private const MFA_TTL_SECONDS = 600;        // 10 minutes
    private const MFA_MAX_ATTEMPTS = 5;
    private const TOKEN_LIFETIME_HOURS = 8;

    /**
     * Step 1: check the password, then email a one-time code.
     */
    public function login(AdminLoginRequest $request)
    {
        $data = $request->validated();
        $email = strtolower(trim($data['email']));

        $admin = Admin::where('email', $email)->first();

        if (!$admin || !Hash::check($data['password'], $admin->password)) {
            Log::warning('admin_login_failed', ['email' => $email, 'ip' => $request->ip()]);

            AdminAuditLogger::log(
                request: $request,
                action: 'admin_login_password_failed',
                admin: $admin,
                email: $email,
                statusCode: 422,
                metadata: ['reason' => $admin ? 'wrong_password' : 'unknown_email'],
            );

            throw ValidationException::withMessages([
                'email' => ['Incorrect email or password.'],
            ]);
        }

        if (!$admin->is_active) {
            AdminAuditLogger::log(
                request: $request,
                action: 'admin_login_blocked_inactive',
                admin: $admin,
                statusCode: 422,
            );

            throw ValidationException::withMessages([
                'email' => ['This admin account has been deactivated.'],
            ]);
        }

        $code = (string) random_int(100000, 999999);
        $mfaToken = Str::random(64);

        cache()->put($this->mfaKey($mfaToken), [
            'admin_id' => $admin->id,
            'code_hash' => hash('sha256', $code),
            'attempts' => 0,
            'expires_at' => now()->getTimestamp() + self::MFA_TTL_SECONDS,
        ], self::MFA_TTL_SECONDS);

        Mail::raw(
            "Your SecureVest admin sign-in code is {$code}.\n\n"
            . "It expires in 10 minutes. If you did not just try to sign in, "
            . "change your admin password immediately and tell the super admin.",
            fn ($message) => $message->to($admin->email)->subject('SecureVest admin sign-in code'),
        );

        Log::info('admin_login_mfa_sent', ['admin_id' => $admin->id, 'ip' => $request->ip()]);

        AdminAuditLogger::log(
            request: $request,
            action: 'admin_login_code_sent',
            admin: $admin,
        );

        return response()->json([
            'message' => 'A sign-in code has been sent to your email.',
            'mfa_token' => $mfaToken,
            'expires_in' => self::MFA_TTL_SECONDS,
        ]);
    }

    /**
     * Step 2: check the emailed code and issue the API token.
     */
    public function verifyLogin(Request $request)
    {
        $data = $request->validate([
            'mfa_token' => ['required', 'string', 'size:64'],
            'code' => ['required', 'digits:6'],
        ]);

        $key = $this->mfaKey($data['mfa_token']);
        $challenge = cache()->get($key);

        if (!is_array($challenge) || ($challenge['expires_at'] ?? 0) < now()->getTimestamp()) {
            cache()->forget($key);

            AdminAuditLogger::log(
                request: $request,
                action: 'admin_login_session_expired',
                admin: is_array($challenge) ? Admin::find($challenge['admin_id'] ?? null) : null,
                statusCode: 422,
            );

            throw ValidationException::withMessages([
                'code' => ['This sign-in session has expired. Please sign in again.'],
            ]);
        }

        if (!hash_equals($challenge['code_hash'], hash('sha256', $data['code']))) {
            $challenge['attempts']++;
            $admin = Admin::find($challenge['admin_id']);

            if ($challenge['attempts'] >= self::MFA_MAX_ATTEMPTS) {
                cache()->forget($key);
                Log::warning('admin_login_mfa_locked', ['admin_id' => $challenge['admin_id'], 'ip' => $request->ip()]);

                AdminAuditLogger::log(
                    request: $request,
                    action: 'admin_login_code_locked',
                    admin: $admin,
                    statusCode: 422,
                    metadata: ['attempts' => $challenge['attempts']],
                );

                throw ValidationException::withMessages([
                    'code' => ['Too many incorrect codes. Please sign in again.'],
                ]);
            }

            $secondsLeft = max(1, $challenge['expires_at'] - now()->getTimestamp());
            cache()->put($key, $challenge, $secondsLeft);

            AdminAuditLogger::log(
                request: $request,
                action: 'admin_login_code_failed',
                admin: $admin,
                statusCode: 422,
                metadata: ['attempts' => $challenge['attempts']],
            );

            $remaining = self::MFA_MAX_ATTEMPTS - $challenge['attempts'];
            throw ValidationException::withMessages([
                'code' => ["Incorrect code. {$remaining} attempt" . ($remaining === 1 ? '' : 's') . ' left.'],
            ]);
        }

        // Code is correct — one use only.
        cache()->forget($key);

        $admin = Admin::find($challenge['admin_id']);

        if (!$admin || !$admin->is_active) {
            AdminAuditLogger::log(
                request: $request,
                action: 'admin_login_blocked_inactive',
                admin: $admin,
                statusCode: 422,
            );

            throw ValidationException::withMessages([
                'code' => ['This admin account is not available.'],
            ]);
        }

        $admin->forceFill(['last_login_at' => now()])->save();

        $token = $admin->createToken(
            'admin_web',
            ['*'],
            now()->addHours(self::TOKEN_LIFETIME_HOURS),
        )->plainTextToken;

        Log::info('admin_login_success', ['admin_id' => $admin->id, 'ip' => $request->ip()]);

        AdminAuditLogger::log(
            request: $request,
            action: 'admin_login_success',
            admin: $admin,
        );

        return response()->json([
            'message' => 'Login successful.',
            'admin' => $admin,
            'token' => $token,
            'expires_in' => self::TOKEN_LIFETIME_HOURS * 3600,
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function me(Request $request)
    {
        return response()->json(['admin' => $request->user()]);
    }

    public function bootstrap(Request $request)
    {
        // Only usable in local/dev, and only if genuinely no admin exists yet —
        // this closes itself off permanently the moment one admin is created.
        abort_unless(app()->environment(['local', 'development']), 404);

        if (Admin::exists()) {
            return response()->json([
                'message' => 'An admin already exists. Use the authenticated admin/admins endpoint instead.',
            ], 403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:admins,email'],
            'password' => ['required', 'string', 'min:12'],
        ]);

        $admin = Admin::create([
            'name' => $data['name'],
            'email' => $data['email'], // lowercased by the model
            'password' => $data['password'], // hashed by the model's 'hashed' cast
            'role' => 'super_admin',
        ]);

        return response()->json([
            'message' => 'First super admin created.',
            'admin' => $admin,
        ], 201);
    }

    private function mfaKey(string $mfaToken): string
    {
        return 'admin_mfa:' . hash('sha256', $mfaToken);
    }
}