<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use App\Support\AdminPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Emergency reset from the server console (e.g. no super admin can sign in).
 * The password is typed hidden.
 *
 *   php artisan admin:reset-password someone@securevests.com
 */
class ResetAdminPassword extends Command
{
    protected $signature = 'admin:reset-password {email}';
    protected $description = 'Set a new password for an admin (entered hidden) and sign them out everywhere';

    public function handle(): int
    {
        $admin = Admin::where('email', strtolower(trim((string) $this->argument('email'))))->first();

        if (!$admin) {
            $this->error('No admin with that email.');
            return self::FAILURE;
        }

        $password = (string) $this->secret("New password for {$admin->email}");
        $confirm = (string) $this->secret('Repeat password');

        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirm],
            ['password' => ['required', 'confirmed', AdminPassword::rule()]],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        $admin->forceFill([
            'password' => $password,
            'password_changed_at' => now(),
            'must_change_password' => false,
        ])->save();

        $admin->tokens()->delete();

        AdminAuditLog::create([
            'admin_id' => null,
            'admin_email' => 'console',
            'action' => 'console admin:reset-password',
            'target_type' => $admin->getMorphClass(),
            'target_id' => $admin->id,
            'status_code' => 200,
            'metadata' => ['email' => $admin->email],
        ]);

        $this->info("Password reset for {$admin->email}. All their sessions were signed out.");

        return self::SUCCESS;
    }
}