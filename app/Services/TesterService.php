<?php

namespace App\Services;

use App\Models\Tester;
use App\Models\User;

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

    public function openCount(): int
    {
        return User::where('is_tester', true)->where('status', '!=', 'closed')->count();
    }
}
