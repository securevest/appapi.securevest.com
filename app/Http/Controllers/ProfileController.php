<?php

namespace App\Http\Controllers;

use App\Mail\OtpMail;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CustomerNotifier;
use App\Services\SecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * My Profile.
 *
 *   GET  profile                 what the profile screen shows
 *   POST profile/email/start     {email, password}  emails a code to the NEW address
 *   POST profile/email/confirm   {code}             switches the email
 *
 * Name, date of birth and phone come from the BVN and cannot be changed in
 * the app. Changing email needs the password, a code sent to the new address,
 * and a trusted device. The old address is told about the change.
 */
class ProfileController extends Controller
{
    private const CODE_MINUTES = 10;
    private const MAX_ATTEMPTS = 5;
    private const RESEND_SECONDS = 30;
    private const CHANGES_PER_DAY = 1;

    public function show(Request $request)
    {
        $u = $request->user();

        return response()->json([
            'profile' => [
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'username' => $u->username,
                'email' => $u->email,
                'phone_number' => $u->phone_number,
                'date_of_birth' => $u->date_of_birth,
                'gender' => $u->gender,
                'tier' => (int) $u->tier,
                'account_number' => $u->vfd_account_number,
                'account_name' => $u->vfd_account_name,
                'address' => $u->address_verified_at
                    ? trim(implode(', ', array_filter([$u->address_line, $u->city, $u->state])))
                    : null,
                'member_since' => $u->created_at?->toIso8601String(),
                'bvn_verified' => $u->bvn_verified_at !== null,
                'can_change_email' => $this->changesToday($u) < self::CHANGES_PER_DAY,
            ],
        ]);
    }

    public function startEmailChange(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:150'],
            'password' => ['required', 'string'],
        ]);

        $email = Str::lower(trim($data['email']));

        if (!Hash::check($data['password'], $user->password)) {
            SecurityEvents::record($user, 'email_change_wrong_password', 'Wrong password while trying to change the account email.', $request);

            throw ValidationException::withMessages(['password' => ['Incorrect password.']]);
        }

        if ($email === Str::lower($user->email)) {
            throw ValidationException::withMessages(['email' => ['This is already your email.']]);
        }

        if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => ['This email is already used by another account.']]);
        }

        if ($this->changesToday($user) >= self::CHANGES_PER_DAY) {
            throw ValidationException::withMessages(['email' => ['You changed your email recently. Please try again tomorrow.']]);
        }

        $pending = Cache::get($this->key($user));
        if ($pending && now()->getTimestamp() - $pending['sent_at'] < self::RESEND_SECONDS) {
            throw ValidationException::withMessages(['email' => ['Please wait a few seconds before requesting another code.']]);
        }

        $code = (string) random_int(100000, 999999);

        Cache::put($this->key($user), [
            'email' => $email,
            'code' => Hash::make($code),
            'attempts' => 0,
            'sent_at' => now()->getTimestamp(),
        ], now()->addMinutes(self::CODE_MINUTES));

        try {
            Mail::to($email)->send(new OtpMail($code, 'email_change'));
        } catch (\Throwable $e) {
            report($e);
        }

        ActivityLogger::log(
            userId: $user->id,
            action: 'email_change_started',
            description: 'Email change started: code sent to the new address',
            request: $request,
            metadata: ['new_email' => $email],
        );

        return response()->json([
            'message' => "We sent a code to {$email}.",
            'email' => $email,
        ]);
    }

    public function confirmEmailChange(Request $request)
    {
        $user = $request->user();
        $data = $request->validate(['code' => ['required', 'string', 'size:6']]);

        $key = $this->key($user);
        $pending = Cache::get($key);

        if (!$pending) {
            throw ValidationException::withMessages(['code' => ['This code has expired. Please start again.']]);
        }

        if ($pending['attempts'] >= self::MAX_ATTEMPTS) {
            Cache::forget($key);
            throw ValidationException::withMessages(['code' => ['Too many attempts. Please start again.']]);
        }

        if (!Hash::check($data['code'], $pending['code'])) {
            $pending['attempts']++;
            Cache::put($key, $pending, now()->addMinutes(self::CODE_MINUTES));

            throw ValidationException::withMessages(['code' => ['Incorrect code.']]);
        }

        Cache::forget($key);
        $old = $user->email;
        $new = $pending['email'];

        DB::transaction(function () use ($user, $new) {
            // Checked again: someone may have taken the address in the last 10 minutes.
            if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$new])->whereKeyNot($user->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['code' => ['This email is already used by another account.']]);
            }

            $user->forceFill(['email' => $new, 'email_verified_at' => now()])->save();
        });

        Cache::put($this->changesKey($user), $this->changesToday($user) + 1, now()->addDay());

        ActivityLogger::log(
            userId: $user->id,
            action: 'email_changed',
            description: 'Account email changed',
            request: $request,
            metadata: ['old_email' => $old, 'new_email' => $new],
        );

        SecurityEvents::record($user, 'email_changed', "Account email changed from {$old} to {$new}.", $request, oncePerWindow: false);

        CustomerNotifier::send($user->id, 'security', 'Email changed', "Your SecureVest email is now {$new}. If this was not you, contact support now.");

        // The old address hears about it, in case the account was taken over.
        try {
            Mail::raw(
                "Hello,\n\nThe email on your SecureVest account was changed to {$new} on "
                . now()->timezone('Africa/Lagos')->format('j M Y, g:i a')
                . ".\n\nIf you did not do this, contact SecureVest support immediately.\n\nSecureVest",
                fn ($m) => $m->to($old)->subject('Your SecureVest email was changed'),
            );
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'message' => 'Email changed.',
            'user' => $user->fresh(),
        ]);
    }

    private function key(User $user): string
    {
        return "email_change:{$user->id}";
    }

    private function changesKey(User $user): string
    {
        return "email_changes_today:{$user->id}";
    }

    private function changesToday(User $user): int
    {
        return (int) Cache::get($this->changesKey($user), 0);
    }
}
