<?php

namespace App\Services;

use App\Models\Tester;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Testers: emails the admins allow to try the app while VFD is off.
 */
class TesterService
{
    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * True while no real money can move.
     * Next piece: read the dashboard VFD switch here as well.
     */
    public function vfdIsOff(): bool
    {
        return ! config('vfd.enabled');
    }

    public function isListed(string $email): bool
    {
        return Tester::where('email', self::normalize($email))->exists();
    }

    public function add(string $email, ?int $adminId = null, ?string $note = null): Tester
    {
        $tester = Tester::firstOrCreate(
            ['email' => self::normalize($email)],
            ['note' => $note, 'added_by' => $adminId],
        );

        // They may have registered already.
        User::whereRaw('lower(email) = ?', [$tester->email])->get()->each(fn (User $u) => $this->flagUser($u));

        return $tester;
    }

    /**
     * Flag the account when its email is listed. Never flags while VFD is on,
     * so a real customer is never treated as a tester.
     */
    public function flagUser(User $user): void
    {
        if ($user->is_tester || ! $this->vfdIsOff() || ! $this->isListed((string) $user->email)) {
            return;
        }

        $user->forceFill(['is_tester' => true])->saveQuietly();
    }

    public function accountFor(Tester $tester): ?User
    {
        return User::withTrashed()->whereRaw('lower(email) = ?', [$tester->email])->first();
    }

    /**
     * Ends testing: every test account is closed and the testers list is cleared.
     *
     * A closed account cannot sign in, has no VFD account number and gives its
     * email and username back, so the person can sign up for real later. The
     * account is soft-deleted, so it drops out of reconciliation and the
     * customer list; its history stays in the ledger.
     *
     * @return int how many accounts were closed
     */
    public function endTesting(?string $reason = null): int
    {
        $closed = 0;

        DB::transaction(function () use (&$closed, $reason) {
            User::where('is_tester', true)->lockForUpdate()->get()->each(function (User $user) use (&$closed, $reason) {
                $this->close($user, $reason);
                $closed++;
            });

            Tester::query()->delete();
        });

        return $closed;
    }

    private function close(User $user, ?string $reason): void
    {
        $user->tokens()->delete();

        $user->forceFill([
            'status' => 'deactivated',
            'email' => 'closed-' . $user->id . '-' . Str::lower(Str::random(6)) . '@closed.securevest.invalid',
            'username' => 'closed' . $user->id . Str::lower(Str::random(4)),
            'phone_number' => null,
            'vfd_account_number' => null,
            'device_token' => null,
        ])->save();

        ActivityLogger::log(
            userId: $user->id,
            action: 'test_account_closed',
            description: 'Test account closed (end of testing)' . ($reason ? ': ' . mb_substr($reason, 0, 300) : ''),
        );

        $user->delete();
    }

    public function openCount(): int
    {
        return User::where('is_tester', true)->where('status', '!=', 'closed')->count();
    }
}
