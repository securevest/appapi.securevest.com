<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Creates an admin from the server console. The password is typed hidden,
 * so it never appears in shell history, AWS command history or logs.
 *
 *   php artisan admin:create --name="Olumide Oludowole" --email=you@securevests.com --role=super_admin
 *   php artisan admin:create --name="Da'u Bashir Bello" --email=mlco@securevests.com --role=compliance
 */
class CreateAdmin extends Command
{
    protected $signature = 'admin:create {--name=} {--email=} {--role=}';
    protected $description = 'Create an admin account (password entered hidden)';

    public function handle(): int
    {
        $name = trim((string) ($this->option('name') ?: $this->ask('Full name')));
        $email = strtolower(trim((string) ($this->option('email') ?: $this->ask('Email'))));
        $role = (string) ($this->option('role') ?: $this->choice('Role', Admin::ROLES, 'support'));

        $password = (string) $this->secret('Password (12+ characters, upper and lower case, a number)');
        $confirm = (string) $this->secret('Repeat password');

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'role' => $role, 'password' => $password, 'password_confirmation' => $confirm],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:admins,email'],
                'role' => ['required', Rule::in(Admin::ROLES)],
                'password' => ['required', 'confirmed', Password::min(12)->mixedCase()->numbers()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        $admin = Admin::create([
            'name' => $name,
            'email' => $email,
            'password' => $password, // hashed by the model
            'role' => $role,
        ]);

        AdminAuditLog::create([
            'admin_id' => null,
            'admin_email' => 'console',
            'admin_role' => null,
            'action' => 'console admin:create',
            'target_type' => $admin->getMorphClass(),
            'target_id' => $admin->id,
            'status_code' => 201,
            'metadata' => ['email' => $admin->email, 'role' => $admin->role],
        ]);

        $this->info("Created {$admin->role} admin #{$admin->id}: {$admin->email}");

        return self::SUCCESS;
    }
}