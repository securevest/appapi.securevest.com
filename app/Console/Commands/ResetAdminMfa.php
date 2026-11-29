<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use Illuminate\Console\Command;

/**
 * Emergency: clears an admin's authenticator when no other super admin can.
 *
 *   php artisan admin:reset-mfa someone@securevests.com
 */
class ResetAdminMfa extends Command
{
    protected $signature = 'admin:reset-mfa {email}';
    protected $description = "Clear an admin's authenticator app; they set it up again at next sign-in";

    public function handle(): int
    {
        $admin = Admin::where('email', strtolower(trim((string) $this->argument('email'))))->first();

        if (!$admin) {
            $this->error('No admin with that email.');
            return self::FAILURE;
        }

        if (!$this->confirm("Reset the authenticator for {$admin->email} and sign them out everywhere?")) {
            return self::FAILURE;
        }

        $admin->forceFill([
            'totp_secret' => null,
            'totp_enabled_at' => null,
            'totp_last_used_step' => null,
            'totp_backup_codes' => null,
        ])->save();

        $admin->tokens()->delete();

        AdminAuditLog::create([
            'admin_id' => null,
            'admin_email' => 'console',
            'action' => 'console admin:reset-mfa',
            'target_type' => $admin->getMorphClass(),
            'target_id' => $admin->id,
            'status_code' => 200,
            'metadata' => ['email' => $admin->email],
        ]);

        $this->info("Authenticator reset for {$admin->email}.");

        return self::SUCCESS;
    }
}