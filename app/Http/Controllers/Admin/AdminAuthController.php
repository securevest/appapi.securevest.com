<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminLoginRequest;
use App\Mail\AdminSecurityMail;
use App\Models\Admin;
use App\Services\AdminAuditLogger;
use App\Services\AdminMfa;
use App\Services\SecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin sign-in.
 *
 * Enrolled admin (authenticator app set up):
 *   1. POST admin/login          {email, password}      -> { mfa_token, method: "totp" }
 *   2. POST admin/login/verify   {mfa_token, code}      -> { token }   (authenticator or backup code)
 *
 * Not yet enrolled (first sign-in, or after a super admin reset the authenticator):
 *   1. POST admin/login          {email, password}      -> { mfa_token, method: "email" }  (code emailed)
 *   2. POST admin/login/verify   {mfa_token, code}      -> { setup_required, setup_token, secret, otpauth_uri }
 *   3. POST admin/login/totp-setup {setup_token, code}  -> { token, backup_codes }
 *
 * Passwords: 5 wrong in a row blocks sign-in for 15 minutes, for the email
 * typed and for the account. Unknown emails get the same block and message.
 * Codes: 5 wrong tries ends the attempt. Tokens expire after 8 hours.
 * An admin with must_change_password cannot sign in until they reset it.
 * Every step is written to admin_audit_logs; lockouts and backup-code use
 * also raise security events for compliance.
 */
class AdminAuthController extends Controller
{
    private const CHALLENGE_TTL_SECONDS = 600;   // 10 minutes
    private const SETUP_TTL_SECONDS = 900;       // 15 minutes
    private const MAX_ATTEMPTS = 5;
    private const TOKEN_LIFETIME_HOURS = 8;
    private const PASSWORD_MAX_FAILURES = 5;
    private const PASSWORD_LOCK_MINUTES = 15;

    public function __construct(private AdminMfa $mfa) {}

    // ─────────────────────────────────────────────────────────────────────
    // Step 1: password
    // ─────────────────────────────────────────────────────────────────────
    public function login(AdminLoginRequest $request)
    {
        $data = $request->validated();
        $email = strtolower(trim($data['email']));

        $admin = Admin::where('email', $email)->first();
        $keys = $this->passwordKeys($email, $admin);

        if ($secondsLeft = $this->lockedFor($keys)) {
            AdminAuditLogger::log(request: $request, action: 'admin_login_refused_locked', admin: $admin, email: $email, statusCode: 422);

            throw ValidationException::withMessages(['email' => [$this->lockedMessage($secondsLeft)]]);
        }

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

            if ($this->countFailure($keys)) {
                AdminAuditLogger::log(request: $request, action: 'admin_login_password_locked', admin: $admin, email: $email, statusCode: 422);

                if ($admin) {
                    SecurityEvents::recordAdmin(
                        $admin,
                        'admin_login_locked',
                        self::PASSWORD_MAX_FAILURES . ' incorrect passwords in a row. Admin sign-in blocked for ' . self::PASSWORD_LOCK_MINUTES . ' minutes.',
                        $request,
                    );

                    $this->mail($admin, 'SecureVest admin sign-in blocked', [
                        'Someone entered the wrong password for your SecureVest admin account ' . self::PASSWORD_MAX_FAILURES . ' times, so sign-in is blocked for ' . self::PASSWORD_LOCK_MINUTES . ' minutes.',
                        'If this was not you, tell a super admin immediately. Your account is still protected by your authenticator app.',
                    ]);
                }

                throw ValidationException::withMessages(['email' => [$this->lockedMessage(self::PASSWORD_LOCK_MINUTES * 60)]]);
            }

            throw ValidationException::withMessages(['email' => ['Incorrect email or password.']]);
        }

        $this->clearFailures($keys);

        if (!$admin->is_active) {
            AdminAuditLogger::log(request: $request, action: 'admin_login_blocked_inactive', admin: $admin, statusCode: 422);

            throw ValidationException::withMessages(['email' => ['This admin account has been deactivated.']]);
        }

        if ($admin->must_change_password) {
            AdminAuditLogger::log(request: $request, action: 'admin_login_blocked_password_reset', admin: $admin, statusCode: 422);

            throw ValidationException::withMessages([
                'email' => ['You must set a new password before signing in. Choose "Forgot password".'],
            ]);
        }

        $mfaToken = Str::random(64);

        // Enrolled: authenticator code next. No email is sent.
        if ($admin->totp_enabled_at) {
            cache()->put($this->challengeKey($mfaToken), [
                'admin_id' => $admin->id,
                'method' => 'totp',
                'attempts' => 0,
                'expires_at' => now()->getTimestamp() + self::CHALLENGE_TTL_SECONDS,
            ], self::CHALLENGE_TTL_SECONDS);

            AdminAuditLogger::log(request: $request, action: 'admin_login_password_ok', admin: $admin, metadata: ['next' => 'totp']);

            return response()->json([
                'message' => 'Enter the 6-digit code from your authenticator app.',
                'mfa_token' => $mfaToken,
                'method' => 'totp',
                'expires_in' => self::CHALLENGE_TTL_SECONDS,
            ]);
        }

        // Not enrolled: prove the mailbox first, then set up the authenticator.
        $code = (string) random_int(100000, 999999);

        cache()->put($this->challengeKey($mfaToken), [
            'admin_id' => $admin->id,
            'method' => 'email',
            'code_hash' => hash('sha256', $code),
            'attempts' => 0,
            'expires_at' => now()->getTimestamp() + self::CHALLENGE_TTL_SECONDS,
        ], self::CHALLENGE_TTL_SECONDS);

        $this->mail($admin, 'SecureVest admin sign-in code', [
            'Use this code to sign in. It expires in 10 minutes.',
            'Next, you will set up an authenticator app (Google Authenticator or Microsoft Authenticator) for future sign-ins.',
            'If you did not just try to sign in, change your admin password immediately and tell a super admin.',
        ], $code);

        AdminAuditLogger::log(request: $request, action: 'admin_login_code_sent', admin: $admin, metadata: ['next' => 'mfa_setup']);

        return response()->json([
            'message' => 'A sign-in code has been sent to your email. After this, you will set up your authenticator app.',
            'mfa_token' => $mfaToken,
            'method' => 'email',
            'expires_in' => self::CHALLENGE_TTL_SECONDS,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Step 2: authenticator / backup code, or the emailed code before setup
    // ─────────────────────────────────────────────────────────────────────
    public function verifyLogin(Request $request)
    {
        $data = $request->validate([
            'mfa_token' => ['required', 'string', 'size:64'],
            'code' => ['required', 'string', 'max:20'],
        ]);

        $key = $this->challengeKey($data['mfa_token']);
        $challenge = $this->openChallenge($request, $key, 'admin_login_session_expired', 'This sign-in session has expired. Please sign in again.');
        $admin = Admin::find($challenge['admin_id']);

        $result = null;

        if ($challenge['method'] === 'email') {
            $code = preg_replace('/\s+/', '', $data['code']);
            $result = preg_match('/^\d{6}$/', $code) && hash_equals($challenge['code_hash'], hash('sha256', $code)) ? 'email' : null;
        } elseif ($admin) {
            $result = $this->mfa->verify($admin, $data['code']);
        }

        if ($result === null) {
            $this->failChallenge($request, $key, $challenge, $admin, 'admin_login_code', 'Incorrect code.', 'Too many incorrect codes. Please sign in again.');
        }

        cache()->forget($key);

        if (!$admin || !$admin->is_active || $admin->must_change_password) {
            AdminAuditLogger::log(request: $request, action: 'admin_login_blocked_inactive', admin: $admin, statusCode: 422);

            throw ValidationException::withMessages(['code' => ['This admin account is not available.']]);
        }

        // Emailed code accepted: now set up the authenticator app.
        if ($result === 'email') {
            $setupToken = Str::random(64);
            $secret = $this->mfa->newSecret();

            cache()->put($this->setupKey($setupToken), [
                'admin_id' => $admin->id,
                'secret' => Crypt::encryptString($secret),
                'attempts' => 0,
                'expires_at' => now()->getTimestamp() + self::SETUP_TTL_SECONDS,
            ], self::SETUP_TTL_SECONDS);

            AdminAuditLogger::log(request: $request, action: 'admin_mfa_setup_started', admin: $admin);

            return response()->json([
                'message' => 'Scan the QR code with your authenticator app, then enter the 6-digit code it shows.',
                'setup_required' => true,
                'setup_token' => $setupToken,
                'secret' => $secret,
                'otpauth_uri' => $this->mfa->uri($admin, $secret),
                'expires_in' => self::SETUP_TTL_SECONDS,
            ]);
        }

        if ($result === 'backup') {
            $admin->refresh();
            $remaining = $this->mfa->backupCodesRemaining($admin);

            AdminAuditLogger::log(request: $request, action: 'admin_login_backup_code_used', admin: $admin, metadata: ['remaining' => $remaining]);

            SecurityEvents::recordAdmin(
                $admin,
                'admin_backup_code_used',
                "A backup code was used to sign in. {$remaining} left.",
                $request,
                oncePerWindow: false,
            );

            $this->mail($admin, 'A SecureVest admin backup code was used', [
                'A backup code was just used to sign in to your SecureVest admin account. You have ' . $remaining . ' left.',
                'If this was not you, tell a super admin immediately.',
            ]);
        }

        return $this->issueToken($request, $admin, $result === 'backup' ? ['backup_codes_remaining' => $this->mfa->backupCodesRemaining($admin)] : []);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Step 3 (first time only): confirm the authenticator app
    // ─────────────────────────────────────────────────────────────────────
    public function setupTotp(Request $request)
    {
        $data = $request->validate([
            'setup_token' => ['required', 'string', 'size:64'],
            'code' => ['required', 'string', 'max:10'],
        ]);

        $key = $this->setupKey($data['setup_token']);
        $setup = $this->openChallenge($request, $key, 'admin_mfa_setup_expired', 'Setup has expired. Please sign in again.');
        $admin = Admin::find($setup['admin_id']);

        $secret = Crypt::decryptString($setup['secret']);
        $step = $this->mfa->checkTotp($secret, $data['code']);

        if ($step === false) {
            $this->failChallenge(
                $request, $key, $setup, $admin, 'admin_mfa_setup_code',
                "That code isn't right. Check your phone's time is set automatically, then try the newest code.",
                'Too many incorrect codes. Please sign in again.',
            );
        }

        cache()->forget($key);

        if (!$admin || !$admin->is_active || $admin->must_change_password) {
            throw ValidationException::withMessages(['code' => ['This admin account is not available.']]);
        }

        $admin->forceFill([
            'totp_secret' => $secret,
            'totp_enabled_at' => now(),
            'totp_last_used_step' => $step,
        ])->save();

        $backupCodes = $this->mfa->issueBackupCodes($admin);

        AdminAuditLogger::log(request: $request, action: 'admin_mfa_enabled', admin: $admin);

        $this->mail($admin, 'Authenticator app set up for your SecureVest admin account', [
            'An authenticator app is now required to sign in to your SecureVest admin account.',
            'Keep your 10 backup codes somewhere safe and offline. Each works once if you lose your phone.',
            'If this was not you, tell a super admin immediately.',
        ]);

        return $this->issueToken($request, $admin, ['backup_codes' => $backupCodes]);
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
        // Only usable in local/dev, and only if genuinely no admin exists yet.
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
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => 'super_admin',
        ]);

        return response()->json(['message' => 'First super admin created.', 'admin' => $admin], 201);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────
    private function issueToken(Request $request, Admin $admin, array $extra = [])
    {
        $admin->forceFill(['last_login_at' => now()])->save();

        $token = $admin->createToken('admin_web', ['*'], now()->addHours(self::TOKEN_LIFETIME_HOURS))->plainTextToken;

        Log::info('admin_login_success', ['admin_id' => $admin->id, 'ip' => $request->ip()]);
        AdminAuditLogger::log(request: $request, action: 'admin_login_success', admin: $admin);

        return response()->json([
            'message' => 'Login successful.',
            'admin' => $admin->fresh(),
            'token' => $token,
            'expires_in' => self::TOKEN_LIFETIME_HOURS * 3600,
        ] + $extra);
    }

    private function openChallenge(Request $request, string $key, string $expiredAction, string $expiredMessage): array
    {
        $challenge = cache()->get($key);

        if (!is_array($challenge) || ($challenge['expires_at'] ?? 0) < now()->getTimestamp()) {
            cache()->forget($key);

            AdminAuditLogger::log(
                request: $request,
                action: $expiredAction,
                admin: is_array($challenge) ? Admin::find($challenge['admin_id'] ?? null) : null,
                statusCode: 422,
            );

            throw ValidationException::withMessages(['code' => [$expiredMessage]]);
        }

        return $challenge;
    }

    /** Counts a wrong code; ends the attempt after MAX_ATTEMPTS. Always throws. */
    private function failChallenge(Request $request, string $key, array $challenge, ?Admin $admin, string $action, string $wrongMessage, string $lockedMessage): never
    {
        $challenge['attempts']++;

        if ($challenge['attempts'] >= self::MAX_ATTEMPTS) {
            cache()->forget($key);
            AdminAuditLogger::log(request: $request, action: "{$action}_locked", admin: $admin, statusCode: 422, metadata: ['attempts' => $challenge['attempts']]);

            if ($admin) {
                SecurityEvents::recordAdmin(
                    $admin,
                    'admin_mfa_locked',
                    self::MAX_ATTEMPTS . ' incorrect sign-in codes in a row'
                        . ($action === 'admin_mfa_setup_code' ? ' during authenticator setup' : '')
                        . '. The sign-in attempt was ended after the correct password.',
                    $request,
                );
            }

            throw ValidationException::withMessages(['code' => [$lockedMessage]]);
        }

        cache()->put($key, $challenge, max(1, $challenge['expires_at'] - now()->getTimestamp()));
        AdminAuditLogger::log(request: $request, action: "{$action}_failed", admin: $admin, statusCode: 422, metadata: ['attempts' => $challenge['attempts']]);

        $left = self::MAX_ATTEMPTS - $challenge['attempts'];

        throw ValidationException::withMessages(['code' => ["{$wrongMessage} {$left} attempt" . ($left === 1 ? '' : 's') . ' left.']]);
    }

    /** @return array<int, array{0: string, 1: string}> [counter key, lock key] pairs */
    private function passwordKeys(string $email, ?Admin $admin): array
    {
        $id = hash('sha256', $email);
        $keys = [["admin_login_failures:email:{$id}", "admin_login_locked:email:{$id}"]];

        if ($admin) {
            $keys[] = ["admin_login_failures:admin:{$admin->id}", "admin_login_locked:admin:{$admin->id}"];
        }

        return $keys;
    }

    /** Seconds until sign-in is allowed again; 0 if not blocked. */
    private function lockedFor(array $keys): int
    {
        $now = now()->getTimestamp();
        $left = 0;

        foreach ($keys as [, $lock]) {
            $left = max($left, (int) cache()->get($lock, 0) - $now);
        }

        return max(0, $left);
    }

    /** Counts a wrong password. Returns true when this one triggered the block. */
    private function countFailure(array $keys): bool
    {
        $ttl = now()->addMinutes(self::PASSWORD_LOCK_MINUTES);
        $blocked = false;

        foreach ($keys as [$counter]) {
            $count = (int) cache()->get($counter, 0) + 1;
            cache()->put($counter, $count, $ttl);

            if ($count >= self::PASSWORD_MAX_FAILURES) {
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

    private function clearFailures(array $keys): void
    {
        foreach ($keys as [$counter]) {
            cache()->forget($counter);
        }
    }

    private function lockedMessage(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return "Too many incorrect attempts. Please try again in {$minutes} minute" . ($minutes === 1 ? '' : 's') . '.';
    }

    private function mail(Admin $admin, string $subject, array $lines, ?string $code = null): void
    {
        try {
            Mail::to($admin->email)->send(new AdminSecurityMail($subject, $lines, $code));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function challengeKey(string $token): string
    {
        return 'admin_mfa:' . hash('sha256', $token);
    }

    private function setupKey(string $token): string
    {
        return 'admin_mfa_setup:' . hash('sha256', $token);
    }
}
