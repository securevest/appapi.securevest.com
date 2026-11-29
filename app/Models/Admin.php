<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property string $role
 * @property \Illuminate\Support\Carbon|null $last_login_at
 * @property bool $is_active
 * @property bool $must_change_password
 * @property \Illuminate\Support\Carbon|null $password_changed_at
 * @property string|null $totp_secret
 * @property \Illuminate\Support\Carbon|null $totp_enabled_at
 * @property int|null $totp_last_used_step
 * @property array|null $totp_backup_codes
 * @property-read bool $mfa_enabled
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string|null $remember_token
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \Laravel\Sanctum\PersonalAccessToken> $tokens
 * @mixin \Eloquent
 */
class Admin extends Authenticatable
{
    use HasApiTokens, Notifiable;

    /**
     * super_admin  admin accounts and access; everything else
     * finance      savings, rates, fees, referral amount, bill prices, reconciliation (CFO)
     * compliance   AML alerts, risk, screening, audit log (MLCO)
     * support      customer look-up, suspend for fraud, card requests
     */
    public const ROLES = ['super_admin', 'finance', 'compliance', 'support'];

    protected $fillable = ['name', 'email', 'password', 'role'];

    protected $hidden = [
        'password',
        'remember_token',
        'totp_secret',
        'totp_last_used_step',
        'totp_backup_codes',
    ];

    protected $appends = ['mfa_enabled'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_changed_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'totp_secret' => 'encrypted',
            'totp_enabled_at' => 'datetime',
            'totp_last_used_step' => 'integer',
            'totp_backup_codes' => 'array',
        ];
    }

    /**
     * Emails are always stored lowercase, however they are entered
     * (API, console, tinker), so sign-in always finds the account.
     */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => $value === null ? null : strtolower(trim($value)),
        );
    }

    protected function mfaEnabled(): Attribute
    {
        return Attribute::make(get: fn () => $this->totp_enabled_at !== null);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }
}