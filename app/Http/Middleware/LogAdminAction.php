<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\AdminAuditLog;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes an admin_audit_logs row for:
 *  - every admin request that changes something (POST, PUT, PATCH, DELETE),
 *    whatever the outcome (success, validation error, role denied), and
 *  - every read of personal or case data: customer searches and records,
 *    screening cases, AML alerts, card requests, cards and card operations,
 *    reconciliation results, KYC address reviews and their documents, and any export.
 *
 * Secrets in the request body are never stored.
 * A logging failure never breaks the admin's request; it is reported instead.
 */
class LogAdminAction
{
    private const REDACTED_FIELDS = [
        'password',
        'password_confirmation',
        'current_password',
        'code',
        'backup_code',
        'secret',
        'totp_secret',
        'mfa_token',
        'change_token',
        'pin',
        'token',
    ];

    private const LOGGED_READS = [
        'api/admin/users',
        'api/admin/users/*',
        'api/admin/screening/users/*',
        'api/admin/aml/alerts/*',
        'api/admin/card-requests/*',
        'api/admin/cards/*',
        'api/admin/reconciliation/runs/*',
        'api/admin/bill-payments/*',
        'api/admin/wallet-freezes',
        'api/admin/kyc-reviews',
        'api/admin/kyc-reviews/*',
        'api/admin/support-tickets',
        'api/admin/support-tickets/*',
        'api/admin/*/export',
        'api/admin/*/*/export',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($this->shouldLog($request)) {
            try {
                $this->record($request, $response);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $response;
    }

    private function shouldLog(Request $request): bool
    {
        if (!in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }

        return $request->is(...self::LOGGED_READS);
    }

    private function record(Request $request, Response $response): void
    {
        $admin = $request->user();
        $route = $request->route();

        $target = null;
        $routeParams = [];

        foreach ($route?->parameters() ?? [] as $name => $value) {
            if ($value instanceof Model) {
                $target ??= $value;
                $routeParams[$name] = $value->getKey();
            } else {
                $routeParams[$name] = $value;
            }
        }

        $input = $request->isMethod('GET')
            ? $request->query()
            : $request->except(self::REDACTED_FIELDS);

        AdminAuditLog::create([
            'admin_id' => $admin instanceof Admin ? $admin->id : null,
            'admin_email' => $admin instanceof Admin ? $admin->email : null,
            'admin_role' => $admin instanceof Admin ? $admin->role : null,
            'action' => $request->method() . ' ' . ($route?->uri() ?? $request->path()),
            'target_type' => $target?->getMorphClass(),
            'target_id' => $target?->getKey(),
            'status_code' => $response->getStatusCode(),
            'metadata' => [
                'route_params' => $routeParams,
                'input' => $input,
            ],
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
        ]);
    }
}
