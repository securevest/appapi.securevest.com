<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Writes admin_audit_logs entries from controller code, for events that
 * happen before an admin is authenticated (sign-in attempts) and so are
 * not seen by the LogAdminAction middleware.
 *
 * Never throws: an audit failure is reported, not shown to the admin.
 */
class AdminAuditLogger
{
    public static function log(
        Request $request,
        string $action,
        ?Admin $admin = null,
        ?string $email = null,
        ?Model $target = null,
        int $statusCode = 200,
        array $metadata = [],
    ): void {
        try {
            AdminAuditLog::create([
                'admin_id' => $admin?->id,
                'admin_email' => $admin?->email ?? ($email !== null ? strtolower(trim($email)) : null),
                'admin_role' => $admin?->role,
                'action' => $action,
                'target_type' => $target?->getMorphClass(),
                'target_id' => $target?->getKey(),
                'status_code' => $statusCode,
                'metadata' => $metadata ?: null,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}