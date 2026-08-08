<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    
    public function register(): void {}

    public function boot(): void
    {

        // Login: keyed by identifier + IP, so an attacker rotating IPs
        // still gets throttled per-account, and someone hammering one IP
        // across many accounts still gets throttled per-IP too.

        RateLimiter::for('login', function (Request $request) {
            $identifierKey = Str::lower((string) $request->input('identifier'));

            return [
                Limit::perMinute(5)->by($identifierKey . '|' . $request->ip()),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(3)->by($request->ip());
        });

        RateLimiter::for('otp-send', function (Request $request) {
            return [
                Limit::perMinute(1)->by($request->input('email') . '|send'), // matches the 30s cooldown, rounds up to 1/min
                Limit::perMinute(10)->by($request->ip()), // stop one IP from farming OTPs across many emails
            ];
        });

    }

}