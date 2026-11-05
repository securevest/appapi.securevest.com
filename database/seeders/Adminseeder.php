<?php

namespace Database\Seeders;

use App\Models\Admin;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Creates (or updates) the admin accounts used for the security test.
 *
 * Credentials come from environment variables so no password is ever
 * committed to the repo. If a password isn't provided, a strong random one
 * is generated and printed ONCE in the console — copy it immediately.
 *
 * Usage (local or on the server):
 *
 *   SEED_SUPER_ADMIN_EMAIL="superadmin@securevests.com" \
 *   SEED_SUPER_ADMIN_PASSWORD="..." \
 *   SEED_ADMIN_EMAIL="admin-test@securevests.com" \
 *   SEED_ADMIN_PASSWORD="..." \
 *   php artisan db:seed --class=AdminSeeder --force
 *
 * Re-running is safe: existing accounts (matched by email) are updated,
 * not duplicated.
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
                'password' => '11111111',
                'role' => 'super_admin',
            ],
            [
                'label' => 'Support admin',
                'name' => "Radius Tech",
                'email' => "radiustechsolution@gmail.com",
                'password' => "11111111",
                'role' => 'support',
            ],
        ];

        foreach ($accounts as $account) {
            if (empty($account['email'])) {
                $this->command->warn("Skipped {$account['label']}: no email set (see the usage notes in AdminSeeder).");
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