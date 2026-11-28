<?php

use App\Http\Middleware\CheckBalanceIntegrity;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureAdminRole;
use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\EnsureIsAdmin;
use App\Http\Middleware\EnsureIsSuperAdmin;
use App\Http\Middleware\EnsureRequestFromApp;
use App\Http\Middleware\LogAdminAction;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Request path: client -> AWS load balancer (VPC 172.31.x.x)
        // -> Elastic Beanstalk nginx on the host -> Docker container (172.17.x.x).
        //
        // Trust every proxy hop on private networks so $request->ip() is the
        // real client IP from X-Forwarded-For. Public IPs are never trusted,
        // so a client can't spoof its IP by sending its own X-Forwarded-For.
        $middleware->trustProxies(
            at: [
                '10.0.0.0/8',
                '172.16.0.0/12',   // covers the AWS default VPC (172.31.x.x) and Docker (172.17.x.x)
                '192.168.0.0/16',
                '127.0.0.1',
            ],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );

        // Security headers on every response (HSTS, nosniff, no X-Powered-By, ...).
        $middleware->append(SecurityHeaders::class);

        $middleware->redirectGuestsTo(fn () => null);

        $middleware->alias([
            'app.origin' => EnsureRequestFromApp::class,
            'account.active' => EnsureAccountIsActive::class,
            'balance.integrity' => CheckBalanceIntegrity::class,
            'idempotent' => EnsureIdempotency::class,
            'is.admin' => EnsureIsAdmin::class,
            'is.super_admin' => EnsureIsSuperAdmin::class,
            'admin.role' => EnsureAdminRole::class,
            'admin.audit' => LogAdminAction::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();