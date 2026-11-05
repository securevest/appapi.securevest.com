<?php

use App\Http\Middleware\CheckBalanceIntegrity;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureIdempotency;
use App\Http\Middleware\EnsureIsAdmin;
use App\Http\Middleware\EnsureIsSuperAdmin;
use App\Http\Middleware\EnsureRequestFromApp;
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
        // Trust the AWS load balancer / Elastic Beanstalk nginx in front of
        // the container, so $request->ip() is the real client IP (from
        // X-Forwarded-For) instead of the Docker gateway 172.17.0.1.
        //
        // '*' is safe ONLY while the EC2 instance accepts web traffic from the
        // load balancer alone (instance security group: port 80 from the
        // load balancer's security group, not 0.0.0.0/0).
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_AWS_ELB,
        );

        $middleware->redirectGuestsTo(fn () => null);

        $middleware->alias([
            'app.origin' => EnsureRequestFromApp::class,
            'account.active' => EnsureAccountIsActive::class,
            'balance.integrity' => CheckBalanceIntegrity::class,
            'idempotent' => EnsureIdempotency::class,
            'is.admin' => EnsureIsAdmin::class,
            'is.super_admin' => EnsureIsSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();