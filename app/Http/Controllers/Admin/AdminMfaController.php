<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AdminSecurityMail;
use App\Models\Admin;
use App\Services\AdminAuditLogger;
use App\Services\AdminMfa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class AdminMfaController extends Controller
{
    public function __construct(private AdminMfa $mfa) {}

    /** GET admin/mfa/status (own account) */
    public function status(Request $request)
    {
        $admin = $request->user();

        return response()->json([
            'enabled' => (bool) $admin->totp_enabled_at,
            'enabled_at' => $admin->totp_enabled_at,
            'backup_codes_remaining' => $this->mfa->backupCodesRemaining($admin),
        ]);
    }

    /** POST admin/mfa/backup-codes {code}: new set, needs a current authenticator code. */
    public function regenerateBackupCodes(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        $admin = $request->user();

        if (!$admin->totp_enabled_at) {
            throw ValidationException::withMessages(['code' => ['Set up your authenticator app first.']]);
        }

        if ($this->mfa->verify($admin, $data['code']) !== 'totp') {
            throw ValidationException::withMessages(['code' => ['Enter a current code from your authenticator app.']]);
        }

        $codes = $this->mfa->issueBackupCodes($admin->fresh());

        $this->mail($admin, 'New SecureVest admin backup codes', [
            'A new set of backup codes was created for your SecureVest admin account. Your old codes no longer work.',
            'If this was not you, tell a super admin immediately.',
        ]);

        return response()->json(['backup_codes' => $codes]);
    }

    /** POST admin/admins/{admin}/reset-mfa {reason} (super admin): for a lost phone. */
    public function reset(Request $request, Admin $admin)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        if ((int) $admin->id === (int) $request->user()->id) {
            throw ValidationException::withMessages(['admin' => ['Ask another super admin to reset your authenticator.']]);
        }

        $admin->forceFill([
            'totp_secret' => null,
            'totp_enabled_at' => null,
            'totp_last_used_step' => null,
            'totp_backup_codes' => null,
        ])->save();

        $admin->tokens()->delete();

        AdminAuditLogger::log($request, 'admin_mfa_reset', $admin, metadata: [
            'reset_by' => $request->user()->email,
            'reason' => $data['reason'],
        ]);

        $this->mail($admin, 'Your SecureVest admin authenticator was reset', [
            'A super admin has reset the authenticator app on your SecureVest admin account, and you have been signed out.',
            'At your next sign-in you will receive an email code, then set up your authenticator app again.',
            'If you did not ask for this, tell a super admin immediately.',
        ]);

        return response()->json(['message' => "{$admin->name}'s authenticator was reset. They will set it up again at their next sign-in."]);
    }

    private function mail(Admin $admin, string $subject, array $lines): void
    {
        try {
            Mail::to($admin->email)->send(new AdminSecurityMail($subject, $lines));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
