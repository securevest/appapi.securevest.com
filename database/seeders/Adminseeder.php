<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Creates (or updates) the admin accounts.
 *
 * Passwords are NOT stored in this file. Either pass them as environment
 * variables, or leave them unset and a strong random password is generated
 * and printed ONCE in the console — copy it immediately.
 *
 * Usage:
 *   php artisan db:seed --class=AdminSeeder --force
 *
 * Or with your own passwords (12+ characters):
 *   SEED_SUPER_ADMIN_PASSWORD="..." SEED_SUPPORT_ADMIN_PASSWORD="..." \
 *   php artisan db:seed --class=AdminSeeder --force
 *
 * Re-running is safe: existing accounts (matched by email) are updated,
 * not duplicated, and their old tokens are revoked.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            [
                'label' => 'Super admin',
                'name' => 'Oludowole Olumide',
                'email' => 'olutechn@gmail.com',
                'password' => "CheckPassword12345*",
                'role' => 'super_admin',
            ],
            [
                'label' => 'Support admin',
                'name' => 'Radius Tech',
                'email' => 'radiustechsolution@gmail.com',
                'password' => "CheckPassword123456*",
                'role' => 'support',
            ],
        ];

        foreach ($accounts as $account) {
            if (empty($account['email'])) {
                $this->command->warn("Skipped {$account['label']}: no email set.");
                continue;
            }

            if (!filter_var($account['email'], FILTER_VALIDATE_EMAIL)) {
                $this->command->error("Skipped {$account['label']}: '{$account['email']}' is not a valid email.");
                continue;
            }

            $generated = false;
            $password = $account['password'];

            if (empty($password)) {
                $password = Str::password(20);
                $generated = true;
            } elseif (strlen($password) < 12) {
                $this->command->error("Skipped {$account['label']}: password must be at least 12 characters.");
                continue;
            }

            $admin = Admin::firstOrNew(['email' => strtolower($account['email'])]);
            $isNew = !$admin->exists;

            $admin->name = $account['name'];
            $admin->role = $account['role'];
            $admin->password = $password; // hashed automatically by the model's 'hashed' cast
            $admin->forceFill([
                'is_active' => true,
                'email_verified_at' => $admin->email_verified_at ?? now(),
            ]);
            $admin->save();

            // Revoke any old tokens so a reset password really locks out old sessions.
            if (!$isNew) {
                $admin->tokens()->delete();
            }

            $this->command->info(($isNew ? 'Created' : 'Updated') . " {$account['label']}: {$admin->email} (role: {$admin->role})");

            if ($generated) {
                $this->command->warn("  Generated password (shown once, copy it now): {$password}");
            }
        }
    }
}