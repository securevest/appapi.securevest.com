<?php

namespace App\Providers;

use App\Services\VfdSwitch;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        /*
         * VFD on/off comes from the dashboard (system_switches), not from
         * VFD_ENABLED. Set it now for this request or command, and again
         * before each queued job, because queue workers run for hours and a
         * super admin may switch VFD off in the meantime.
         */
        if ($this->shouldReadVfdSwitch()) {
            $this->app->make(VfdSwitch::class)->apply();
            Queue::looping(fn () => $this->app->make(VfdSwitch::class)->apply());
        }

        /*
         * Password policy, used everywhere via Password::defaults()
         * (registration, password reset, password change). Fixes AUTH-05:
         * 8+ characters, upper + lower case, a number and a symbol.
         *
         * The check against known data breaches (haveibeenpwned range API) is
         * off unless PASSWORD_CHECK_BREACHED=true is set on the server.
         */
        Password::defaults(function () {
            $rule = Password::min(8)->letters()->mixedCase()->numbers()->symbols();

            return config('passwords.check_breached', false) ? $rule->uncompromised() : $rule;
        });

        /*
         * Rate limits.
         *
         * Rules of thumb used below:
         *  - Anything an authenticated user does is keyed by USER ID, so one
         *    user can never use up another user's allowance.
         *  - Unauthenticated endpoints are keyed by the account being targeted
         *    (email / identifier) + IP, plus a wider per-IP cap.
         *  - Per-IP limits only work because bootstrap/app.php trusts the load
         *    balancer's X-Forwarded-For header (otherwise every request looks
         *    like it comes from the Docker gateway IP).
         */

        // Password login: per account+IP, per account per hour, and per IP across accounts.
        RateLimiter::for('login', function (Request $request) {
            $identifier = Str::lower((string) $request->input('identifier'));

            return [
                Limit::perMinute(5)->by('login|' . $identifier . '|' . $request->ip()),
                // Hourly cap per account, whatever the IP — slows long-running
                // password guessing against one account (AUTH-01a).
                Limit::perHour(20)->by('login-hour|' . $identifier),
                Limit::perMinute(20)->by('login-ip|' . $request->ip()),
            ];
        });

        // Admin login: separate bucket, keyed by the admin email.
        RateLimiter::for('admin-login', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute(5)->by('admin-login|' . $email . '|' . $request->ip()),
                Limit::perHour(20)->by('admin-login-email|' . $email),
                Limit::perMinute(10)->by('admin-login-ip|' . $request->ip()),
            ];
        });

        // OTP verification (login/verify, otp/verify, password/verify-otp,
        // password/reset): keyed by the target email so OTPs can't be brute
        // forced by rotating IPs, plus a per-IP cap.
        RateLimiter::for('otp-verify', function (Request $request) {
            $email = Str::lower((string) ($request->input('email') ?? $request->input('identifier')));

            return [
                Limit::perMinute(5)->by('otp-verify|' . $email),
                Limit::perHour(20)->by('otp-verify-hour|' . $email),
                Limit::perMinute(20)->by('otp-verify-ip|' . $request->ip()),
            ];
        });

        // Sign-up. Many Nigerian mobile users share one public IP (carrier NAT),
        // so the per-IP limit is generous; the per-email limit is what stops
        // hammering one address. Real abuse (many accounts from one phone) is
        // a device problem, not an IP one.
        RateLimiter::for('register', function (Request $request) {
            $email = Str::lower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by('register|' . $email . '|' . $request->ip()),
                Limit::perHour(20)->by('register-email|' . $email),
                Limit::perMinute(15)->by('register-ip|' . $request->ip()),
                Limit::perHour(100)->by('register-ip-hour|' . $request->ip()),
            ];
        });

        // Sending OTPs (SMS/email cost money): per target + per IP. For
        // authenticated "request-otp" routes, also per user.
        // Each kind of code (login, PIN change, password change...) has its own
        // per-minute limit, so asking for a PIN-change code doesn't block a
        // password-change code straight after. OtpService still keeps a 30s
        // gap between codes for the same account.
        RateLimiter::for('otp-send', function (Request $request) {
            $target = Str::lower((string) ($request->input('email') ?? $request->input('identifier') ?? ''));
            $kind = $request->path() . '|' . (string) $request->input('purpose', '');
            $wait = $this->tooMany('Please wait a minute before asking for another code.');

            $limits = [
                Limit::perMinute(2)->by('otp-send|' . $kind . '|' . $target . '|' . ($request->user()?->id ?? 'guest'))->response($wait),
                Limit::perMinute(10)->by('otp-send-ip|' . $request->ip())->response($wait), // stop one IP farming OTPs across many emails
            ];

            if ($request->user()) {
                $limits[] = Limit::perHour(15)->by('otp-send-user|' . $request->user()->id)
                    ->response($this->tooMany('You have asked for a lot of codes. Please try again in an hour.'));
            }

            return $limits;
        });

        // Transaction PIN checks and PIN/password changes: per user.
        RateLimiter::for('pin', function (Request $request) {
            return Limit::perMinute(5)->by('pin|' . $this->userKey($request))
                ->response($this->tooMany('Too many tries. Please wait a minute and try again.'));
        });

        // Money movement (transfers, bills, savings, cards): per user.
        RateLimiter::for('transactions', function (Request $request) {
            return [
                Limit::perMinute(10)->by('txn|' . $this->userKey($request)),
                Limit::perHour(100)->by('txn-hour|' . $this->userKey($request)),
            ];
        });

        // Lookups that hit paid third-party APIs or reveal whether an account
        // exists (resolve-account, resolve-user, KYC, meter/IUC validation).
        RateLimiter::for('lookups', function (Request $request) {
            return [
                Limit::perMinute(10)->by('lookup|' . $this->userKey($request)),
                Limit::perDay(200)->by('lookup-day|' . $this->userKey($request)),
            ];
        });

        // KYC calls cost money per request.
        RateLimiter::for('kyc', function (Request $request) {
            return [
                Limit::perMinute(3)->by('kyc|' . $this->userKey($request)),
                Limit::perDay(10)->by('kyc-day|' . $this->userKey($request)),
            ];
        });

        // General authenticated API traffic.
        RateLimiter::for('api-user', function (Request $request) {
            return Limit::perMinute(120)->by('api|' . $this->userKey($request));
        });
    }

    /**
     * Build and deploy commands (composer's package:discover, config/route
     * caching, migrations) run when there may be no database yet, and don't
     * move money, so they skip reading the switch.
     */
    private function shouldReadVfdSwitch(): bool
    {
        if (!$this->app->runningInConsole() || $this->app->runningUnitTests()) {
            return true;
        }

        $command = (string) ($_SERVER['argv'][1] ?? '');

        foreach (['package:', 'config:', 'route:', 'view:', 'event:', 'optimize', 'key:', 'migrate', 'db:', 'storage:', 'vendor:', 'list', 'about', 'clear-compiled', 'cache:', 'tinker'] as $prefix) {
            if ($command === '' || str_starts_with($command, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Per-user key when authenticated (works for both User and Admin
     * models), falling back to IP.
     */
    private function userKey(Request $request): string
    {
        $user = $request->user();

        return $user
            ? class_basename($user) . ':' . $user->getAuthIdentifier()
            : 'ip:' . $request->ip();
    }

    /** A readable 429 instead of Laravel's "Too Many Attempts.". */
    private function tooMany(string $message): \Closure
    {
        return fn (Request $request, array $headers) => response()->json(['message' => $message], 429, $headers);
    }
}
