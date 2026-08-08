<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminLoginRequest;
use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AdminAuthController extends Controller
{
    public function login(AdminLoginRequest $request)
    {
        $data = $request->validated();

        $admin = Admin::where('email', $data['email'])->first();

        if (!$admin || !Hash::check($data['password'], $admin->password)) {
            throw ValidationException::withMessages([
                'email' => ['Incorrect email or password.'],
            ]);
        }

        if (!$admin->is_active) {
            throw ValidationException::withMessages([
                'email' => ['This admin account has been deactivated.'],
            ]);
        }

        $admin->forceFill(['last_login_at' => now()])->save();

        $token = $admin->createToken('admin_web')->plainTextToken;

        return response()->json([
            'message' => 'Login successful.',
            'admin' => $admin,
            'token' => $token,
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
        // this closes itself off permanently the moment one admin is created,
        // so it can never be used to slip in an unauthorized extra admin later.
        abort_unless(app()->environment(['local', 'development']), 404);

        if (Admin::exists()) {
            return response()->json([
                'message' => 'An admin already exists. Use the authenticated admin/admins endpoint instead.',
            ], 403);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:admins,email'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $admin = Admin::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => 'super_admin',
        ]);

        return response()->json([
            'message' => 'First super admin created.',
            'admin' => $admin,
        ], 201);
    }


}