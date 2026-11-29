<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Super admin only. Creating and deactivating admins is recorded in
 * admin_audit_logs by the LogAdminAction middleware (passwords redacted).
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
            'password' => ['required', 'string', Password::min(12)->mixedCase()->numbers()],
            'role' => ['required', Rule::in(Admin::ROLES)],
        ]);

        $admin = Admin::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'], // hashed by the model's 'hashed' cast
            'role' => $data['role'],
        ]);

        return response()->json(['message' => 'Admin created.', 'admin' => $admin], 201);
    }

    public function deactivate(Request $request, Admin $admin)
    {
        if ($request->user()->id === $admin->id) {
            throw ValidationException::withMessages([
                'admin' => ['You cannot deactivate your own account.'],
            ]);
        }

        if (!$admin->is_active) {
            throw ValidationException::withMessages([
                'admin' => ['This admin is already deactivated.'],
            ]);
        }

        $admin->forceFill(['is_active' => false])->save();
        $admin->tokens()->delete();

        return response()->json(['message' => 'Admin deactivated.']);
    }
}