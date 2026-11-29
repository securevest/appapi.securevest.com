<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AdminSecurityMail;
use App\Models\Admin;
use App\Services\AdminAuditLogger;
use App\Support\AdminPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin password reset, change and forced reset.
 *
 * Codes: 6 digits, 15 minutes, 5 wrong tries, one use. Only a hash of the
 * code is stored, in the cache, never in the database.
 */
class AdminPasswordController extends Controller
{
    private const CODE_TTL_SECONDS = 900;
    private const MAX_ATTEMPTS = 5;
    private const RESEND_COOLDOWN_SECONDS = 60;

    // ─────────────────────────────────────────────────────────────────────
    // Forgot password (not signed in)
    // ─────────────────────────────────────────────────────────────────────
    public function forgot(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = strtolower(trim($data['email']));

        // Same answer whatever happens, so this can't be used to find admin emails.
        $answer = response()->json([
            'message' => 'If that email belongs to an admin, we have sent a reset code. It expires in 15 minutes.',
        ]);

        $admin = Admin::where('email', $email)->first();

        if (!$admin || !$admin->is_active) {
            AdminAuditLogger::log($request, 'admin_password_reset_refused', $admin, $email, statusCode: 200, metadata: [
                'reason' => $admin ? 'inactive_admin' : 'unknown_email',
            ]);

            return $answer;
        }

        $key = $this->resetKey($email);
        $existing = Cache::get($key);

        if (is_array($existing) && ($existing['issued_at'] ?? 0) > now()->getTimestamp() - self::RESEND_COOLDOWN_SECONDS) {
            return $answer;
        }

        $code = $this->issueCode($key, $admin);

        $this->mail($admin, 'SecureVest admin password reset code', [
            'Use this code to reset your SecureVest admin password. It expires in 15 minutes.',
            'If you did not ask for this, ignore this email and tell a super admin.',
        ], $code);

        AdminAuditLogger::log($request, 'admin_password_reset_requested', $admin);

        return $answer;
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'confirmed', AdminPassword::rule()],
        ]);

        $key = $this->resetKey(strtolower(trim($data['email'])));
        $admin = $this->checkCode($request, $key, $data['code'], 'admin_password_reset');

        $this->setPassword($request, $admin, $data['password'], 'admin_password_reset');
        Cache::forget($key);

        return response()->json(['message' => 'Your password has been reset. Sign in with your new password.']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Change password (signed in)
    // ─────────────────────────────────────────────────────────────────────
    public function requestChange(Request $request)
    {
        $data = $request->validate(['current_password' => ['required', 'string']]);
        $admin = $request->user();

        if (!Hash::check($data['current_password'], $admin->password)) {
            AdminAuditLogger::log($request, 'admin_password_change_wrong_current', $admin, statusCode: 422);

            throw ValidationException::withMessages([
                'current_password' => ['Your current password is incorrect.'],
            ]);
        }

        $changeToken = Str::random(64);
        $code = $this->issueCode($this->changeKey($changeToken), $admin);

        $this->mail($admin, 'SecureVest admin password change code', [
            'Use this code to confirm your new SecureVest admin password. It expires in 15 minutes.',
            'If you did not start this, change your password now and tell a super admin.',
        ], $code);

        return response()->json([
            'message' => 'We have sent a code to your email.',
            'change_token' => $changeToken,
            'expires_in' => self::CODE_TTL_SECONDS,
        ]);
    }

    public function change(Request $request)
    {
        $data = $request->validate([
            'change_token' => ['required', 'string', 'size:64'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'confirmed', AdminPassword::rule()],
        ]);

        $key = $this->changeKey($data['change_token']);
        $admin = $this->checkCode($request, $key, $data['code'], 'admin_password_change');

        if ((int) $admin->id !== (int) $request->user()->id) {
            throw ValidationException::withMessages(['code' => ['This code is not for your account.']]);
        }

        $this->setPassword($request, $admin, $data['password'], 'admin_password_change', $request->user()->currentAccessToken()?->id);
        Cache::forget($key);

        return response()->json(['message' => 'Password changed. Your other sessions have been signed out.']);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Forced reset (super admin)
    // ─────────────────────────────────────────────────────────────────────
    public function forceReset(Request $request, Admin $admin)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        if ((int) $admin->id === (int) $request->user()->id) {
            throw ValidationException::withMessages(['admin' => ['Use Change password for your own account.']]);
        }

        if (!$admin->is_active) {
            throw ValidationException::withMessages(['admin' => ['This admin is deactivated.']]);
        }

        $admin->forceFill(['must_change_password' => true])->save();
        $admin->tokens()->delete();

        AdminAuditLogger::log($request, 'admin_password_reset_forced', $admin, metadata: [
            'forced_by' => $request->user()->email,
            'reason' => $data['reason'],
        ]);

        $this->mail($admin, 'SecureVest admin: set a new password', [
            'A super admin has asked you to set a new password, and you have been signed out.',
            'On the admin sign-in page, choose "Forgot password" and follow the steps.',
        ]);

        return response()->json(['message' => "{$admin->name} has been signed out and must set a new password."]);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────
    private function issueCode(string $key, Admin $admin): string
    {
        $code = (string) random_int(100000, 999999);

        Cache::put($key, [
            'admin_id' => $admin->id,
            'code_hash' => hash('sha256', $code),
            'attempts' => 0,
            'issued_at' => now()->getTimestamp(),
            'expires_at' => now()->getTimestamp() + self::CODE_TTL_SECONDS,
        ], self::CODE_TTL_SECONDS);

        return $code;
    }

    private function checkCode(Request $request, string $key, string $code, string $action): Admin
    {
        $challenge = Cache::get($key);

        if (!is_array($challenge) || ($challenge['expires_at'] ?? 0) < now()->getTimestamp()) {
            Cache::forget($key);

            throw ValidationException::withMessages(['code' => ['This code has expired. Please request a new one.']]);
        }

        if (!hash_equals($challenge['code_hash'], hash('sha256', $code))) {
            $challenge['attempts']++;
            $admin = Admin::find($challenge['admin_id']);

            if ($challenge['attempts'] >= self::MAX_ATTEMPTS) {
                Cache::forget($key);
                AdminAuditLogger::log($request, "{$action}_code_locked", $admin, statusCode: 422);

                throw ValidationException::withMessages(['code' => ['Too many incorrect codes. Please request a new one.']]);
            }

            Cache::put($key, $challenge, max(1, $challenge['expires_at'] - now()->getTimestamp()));
            AdminAuditLogger::log($request, "{$action}_code_failed", $admin, statusCode: 422, metadata: ['attempts' => $challenge['attempts']]);

            $left = self::MAX_ATTEMPTS - $challenge['attempts'];

            throw ValidationException::withMessages(['code' => ["Incorrect code. {$left} attempt" . ($left === 1 ? '' : 's') . ' left.']]);
        }

        $admin = Admin::find($challenge['admin_id']);

        if (!$admin || !$admin->is_active) {
            Cache::forget($key);

            throw ValidationException::withMessages(['code' => ['This admin account is not available.']]);
        }

        return $admin;
    }

    private function setPassword(Request $request, Admin $admin, string $password, string $action, ?int $keepTokenId = null): void
    {
        if (Hash::check($password, $admin->password)) {
            throw ValidationException::withMessages(['password' => ['Choose a password different from your current one.']]);
        }

        $admin->forceFill([
            'password' => $password, // hashed by the model
            'password_changed_at' => now(),
            'must_change_password' => false,
        ])->save();

        $tokens = $admin->tokens();

        if ($keepTokenId) {
            $tokens->where('id', '!=', $keepTokenId);
        }

        $tokens->delete();

        AdminAuditLogger::log($request, $action, $admin);

        $this->mail($admin, 'Your SecureVest admin password was changed', [
            'Your SecureVest admin password was changed on ' . now()->format('j M Y, H:i') . ' (WAT).',
            'If this was not you, contact a super admin immediately.',
        ]);
    }

    private function mail(Admin $admin, string $subject, array $lines, ?string $code = null): void
    {
        try {
            Mail::to($admin->email)->send(new AdminSecurityMail($subject, $lines, $code));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function resetKey(string $email): string
    {
        return 'admin_pw_reset:' . hash('sha256', $email);
    }

    private function changeKey(string $token): string
    {
        return 'admin_pw_change:' . hash('sha256', $token);
    }
}
