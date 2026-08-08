<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureIsAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $actor = $request->user();

        if (!$actor instanceof Admin) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        if (!$actor->is_active) {
            $actor->currentAccessToken()?->delete();
            return response()->json(['message' => 'This admin account has been deactivated.'], 403);
        }

        return $next($request);
    }
}