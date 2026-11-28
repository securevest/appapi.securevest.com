<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to specific admin roles.
 *
 * Usage: ->middleware('admin.role:super_admin,compliance')
 *
 * Must run after auth:sanctum and is.admin.
 */
class EnsureAdminRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $admin = $request->user();

        if (!$admin instanceof Admin || !in_array($admin->role, $roles, true)) {
            return response()->json([
                'message' => 'Your admin role does not allow this action.',
            ], 403);
        }

        return $next($request);
    }
}