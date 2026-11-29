<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\AdminSecurityMail;
use App\Models\Admin;
use App\Services\AdminAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super admin only. Every request is also recorded in admin_audit_logs by
 * the LogAdminAction middleware, including the reason given.
 *
 * New admins are created without a password anyone knows: the account gets
 * a random password and must_change_password, and the new admin sets their
 * own password with "Forgot password", then sets up their authenticator.
 */
class AdminManagementController extends Controller
{
    public function index()
    {
        return response()->json(['admins' => Admin::orderBy('name')->get()]);
    }

    public function store(Request $request)
    {
        // Normalise before validation so "Joy@X.com" and "joy@x.com"
        // are treated as the same address by the unique check.
        $request->merge([
            'email' => strtolower(trim((string) $request->input('email'))),
        ]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:admins,email'],
            'role' => ['required', Rule::in(Admin::ROLES)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $admin = Admin::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Str::password(32), // never shown to anyone; replaced by the admin
            'role' => $data['role'],
        ]);

        $admin->forceFill(['is_active' => true, 'must_change_password' => true])->save();

        AdminAuditLogger::log($request, 'admin_created', $admin, metadata: [
            'role' => $data['role'],
            'created_by' => $request->user()->email,
            'reason' => $data['reason'],
        ]);

        $this->mail($admin, 'Your SecureVest admin account', [
            "{$request->user()->name} has created a SecureVest admin account for you with the role: " . str_replace('_', ' ', $admin->role) . '.',
            'To start, go to ' . config('app.admin_url', 'https://adminvest.securevests.com') . ', choose "Forgot password" and enter this email address. You will get a code to set your own password.',
            'After that, you will set up an authenticator app (Google Authenticator or Microsoft Authenticator), which you will need every time you sign in.',
            'If you were not expecting this, ignore this email.',
        ]);

        return response()->json([
            'message' => "{$admin->name} has been added. They have been emailed how to set their password.",
            'admin' => $admin->fresh(),
        ], 201);
    }

    public function deactivate(Request $request, Admin $admin)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);

        if ((int) $request->user()->id === (int) $admin->id) {
            throw ValidationException::withMessages(['admin' => ['You cannot deactivate your own account.']]);
        }

        if (!$admin->is_active) {
            throw ValidationException::withMessages(['admin' => ['This admin is already deactivated.']]);
        }

        if ($admin->role === 'super_admin' && Admin::where('role', 'super_admin')->where('is_active', true)->count() <= 1) {
            throw ValidationException::withMessages(['admin' => ['This is the last active super admin.']]);
        }

        $admin->forceFill(['is_active' => false])->save();
        $admin->tokens()->delete();

        AdminAuditLogger::log($request, 'admin_deactivated', $admin, metadata: [
            'deactivated_by' => $request->user()->email,
            'reason' => $data['reason'],
        ]);

        $this->mail($admin, 'Your SecureVest admin account was deactivated', [
            'Your SecureVest admin account has been deactivated and you have been signed out.',
            'If you think this is a mistake, speak to a super admin.',
        ]);

        return response()->json(['message' => "{$admin->name} has been deactivated and signed out."]);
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
