<?php

namespace App\Services;

use App\Models\Admin;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

/**
 * Authenticator-app (TOTP) codes and one-time backup codes for admins.
 */
class AdminMfa
{
    private const ISSUER = 'SecureVest Admin';
    private const BACKUP_CODE_COUNT = 10;
    private const BACKUP_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I
    private const WINDOW = 1; // allow one 30-second step of clock drift either side

    private Google2FA $g2fa;

    public function __construct()
    {
        $this->g2fa = new Google2FA();
    }

    public function newSecret(): string
    {
        return $this->g2fa->generateSecretKey(32);
    }

    /** otpauth:// link the dashboard turns into a QR code. */
    public function uri(Admin $admin, string $secret): string
    {
        return $this->g2fa->getQRCodeUrl(self::ISSUER, $admin->email, $secret);
    }

    /**
     * Checks a 6-digit code against a secret. Returns the 30-second time step
     * the code belongs to, or false.
     *
     * $lastStep blocks reuse: only a step newer than it is accepted.
     * Always passes a number to google2fa: with null it returns `true`
     * instead of the step, which would break the reuse check.
     */
    public function checkTotp(string $secret, string $code, ?int $lastStep = null): int|false
    {
        $code = preg_replace('/\s+/', '', $code);

        if (!preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $result = $this->g2fa->verifyKeyNewer($secret, $code, $lastStep ?? 0, self::WINDOW);

        if ($result === false) {
            return false;
        }

        // Safety net: never store a boolean as the step.
        if ($result === true) {
            return (int) $this->g2fa->getTimestamp();
        }

        return (int) $result;
    }

    /**
     * Verifies a sign-in code for an enrolled admin: an authenticator code
     * (each usable once) or a backup code (each usable once).
     * Returns 'totp', 'backup' or null.
     */
    public function verify(Admin $admin, string $code): ?string
    {
        return DB::transaction(function () use ($admin, $code) {
            $locked = Admin::whereKey($admin->id)->lockForUpdate()->first();

            if (!$locked || !$locked->totp_enabled_at || !$locked->totp_secret) {
                return null;
            }

            $step = $this->checkTotp($locked->totp_secret, $code, $locked->totp_last_used_step);

            if ($step !== false) {
                $locked->forceFill(['totp_last_used_step' => $step])->save();
                return 'totp';
            }

            $hash = $this->hashBackupCode($code);
            $codes = $locked->totp_backup_codes ?? [];

            if ($hash !== null && in_array($hash, $codes, true)) {
                $locked->forceFill(['totp_backup_codes' => array_values(array_diff($codes, [$hash]))])->save();
                return 'backup';
            }

            return null;
        });
    }

    /**
     * Replaces the admin's backup codes. Returns the new codes in plain text:
     * shown to the admin once, never stored.
     *
     * @return string[]
     */
    public function issueBackupCodes(Admin $admin): array
    {
        $plain = [];

        for ($i = 0; $i < self::BACKUP_CODE_COUNT; $i++) {
            $raw = '';
            for ($j = 0; $j < 8; $j++) {
                $raw .= self::BACKUP_ALPHABET[random_int(0, strlen(self::BACKUP_ALPHABET) - 1)];
            }
            $plain[] = substr($raw, 0, 4) . '-' . substr($raw, 4);
        }

        $admin->forceFill([
            'totp_backup_codes' => array_map(fn ($c) => $this->hashBackupCode($c), $plain),
        ])->save();

        return $plain;
    }

    public function backupCodesRemaining(Admin $admin): int
    {
        return count($admin->totp_backup_codes ?? []);
    }

    private function hashBackupCode(string $code): ?string
    {
        $normalised = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        if (strlen($normalised) !== 8) {
            return null;
        }

        return hash_hmac('sha256', $normalised, (string) config('app.key'));
    }
}