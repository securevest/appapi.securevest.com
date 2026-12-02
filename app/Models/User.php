<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string|null $first_name
 * @property string|null $last_name
 * @property string $username
 * @property string $email
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string|null $phone_number
 * @property \Illuminate\Support\Carbon|null $phone_verified_at
 * @property string $password
 * @property string|null $pin
 * @property \Illuminate\Support\Carbon|null $pin_set_at
 * @property int $tier
 * @property string|null $date_of_birth
 * @property string|null $gender
 * @property string|null $nin
 * @property string|null $nin_hash
 * @property \Illuminate\Support\Carbon|null $nin_verified_at
 * @property string|null $bvn
 * @property string|null $bvn_hash
 * @property \Illuminate\Support\Carbon|null $bvn_verified_at
 * @property string|null $address_line
 * @property string|null $city
 * @property string|null $state
 * @property string $country
 * @property \Illuminate\Support\Carbon|null $address_verified_at
 * @property string|null $profile_photo_url
 * @property numeric $ngn_balance
 * @property numeric $usd_balance
 * @property string|null $otp_code
 * @property \Illuminate\Support\Carbon|null $otp_expires_at
 * @property string|null $otp_purpose
 * @property int $otp_attempts
 * @property string|null $referral_code
 * @property int|null $referred_by
 * @property string|null $vfd_account_number
 * @property string|null $vfd_account_name
 * @property \Illuminate\Support\Carbon|null $vfd_account_created_at
 * @property string $status
 * @property bool $is_tester
 * @property int|null $risk_score
 * @property string|null $risk_level
 * @property array|null $risk_factors
 * @property \Illuminate\Support\Carbon|null $risk_assessed_at
 * @property string|null $risk_override_level
 * @property string|null $risk_override_reason
 * @property int|null $risk_override_by
 * @property \Illuminate\Support\Carbon|null $risk_override_at
 * @property-read string|null $effective_risk_level
 * @property string|null $card_holder_id
 * @property \Illuminate\Support\Carbon|null $card_holder_created_at
 * @property string|null $card_id_type
 * @property string|null $card_id_number
 * @property \Illuminate\Support\Carbon|null $card_id_expiry
 * @property string|null $card_id_image_path
 * @property string|null $card_selfie_path
 * @property array|null $card_billing_address
 * @property \Illuminate\Support\Carbon|null $card_kyc_uploaded_at
 * @property string|null $device_token
 * @property \Illuminate\Support\Carbon|null $last_login_at
 * @property string|null $remember_token
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @mixin \Eloquent
 */
class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected static function booted(): void
    {
        // A registered email on the testers list is flagged as a tester
        // the moment the account is created (only while VFD is off).
        static::created(function (User $user) {
            app(\App\Services\TesterService::class)->flagUser($user);
        });
    }

    /**
     * Risk fields: shown only in admin responses (call makeVisible), never
     * to the customer, since revealing a risk rating would tip them off.
     */
    public const RISK_FIELDS = [
        'risk_score',
        'risk_level',
        'risk_factors',
        'risk_assessed_at',
        'risk_override_level',
        'risk_override_reason',
        'risk_override_by',
        'risk_override_at',
    ];

    protected $fillable = [
        'first_name',
        'last_name',
        'username',
        'email',
        'phone_number',
        'password',
        'date_of_birth',
        'gender',
        'referral_code',
        'referred_by',
    ];

    /**
     * Never sent to the app in any JSON response.
     *
     * Secrets (password, PIN, NIN, BVN and their hashes, OTP), internal
     * bookkeeping fields, card KYC documents, and AML risk fields.
     * Fixes finding API-06.
     */
    protected $hidden = [
        // Secrets
        'password',
        'pin',
        'nin',
        'nin_hash',
        'bvn',
        'bvn_hash',
        'otp_code',
        'remember_token',

        // Internal state
        'otp_expires_at',
        'otp_purpose',
        'otp_attempts',
        'device_token',
        'referred_by',
        'deleted_at',

        // Card issuer profile and documents
        'card_holder_id',
        'card_id_number',
        'card_id_image_path',
        'card_selfie_path',
        'card_billing_address',

        // AML (admin only)
        'risk_score',
        'risk_level',
        'risk_factors',
        'risk_assessed_at',
        'risk_override_level',
        'risk_override_reason',
        'risk_override_by',
        'risk_override_at',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'pin_set_at' => 'datetime',
            'nin_verified_at' => 'datetime',
            'bvn_verified_at' => 'datetime',
            'address_verified_at' => 'datetime',
            'otp_expires_at' => 'datetime',
            'last_login_at' => 'datetime',
            'vfd_account_created_at' => 'datetime',
            'password' => 'hashed',
            'pin' => 'hashed',
            'nin' => 'encrypted',
            'bvn' => 'encrypted',
            'is_tester' => 'boolean',
            'ngn_balance' => 'decimal:2',
            'usd_balance' => 'decimal:2',
            'risk_factors' => 'array',
            'risk_assessed_at' => 'datetime',
            'risk_override_at' => 'datetime',
            'card_holder_created_at' => 'datetime',
            'card_id_number' => 'encrypted',
            'card_id_expiry' => 'date',
            'card_billing_address' => 'array',
            'card_kyc_uploaded_at' => 'datetime',
        ];
    }

    /**
     * The rating that applies: the MLCO's override if set, otherwise the
     * calculated rating. Not appended by default; admin responses append it.
     */
    protected function effectiveRiskLevel(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->risk_override_level ?? $this->risk_level,
        );
    }

    /**
     * Test mode applies to a tester account, and only while VFD is off.
     */
    public function inTestMode(): bool
    {
        return (bool) $this->is_tester && app(\App\Services\TesterService::class)->vfdIsOff();
    }

    public function referredUsers()
    {
        return $this->hasMany(User::class, 'referred_by');
    }

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referred_by');
    }

    public function devices()
    {
        return $this->hasMany(Device::class);
    }

    public function activityLogs()
    {
        return $this->hasMany(ActivityLog::class);
    }

    public function statusLogs()
    {
        return $this->hasMany(AccountStatusLog::class, 'user_id');
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function beneficiaries()
    {
        return $this->hasMany(Beneficiary::class);
    }

    public function virtualAccounts()
    {
        return $this->hasMany(VirtualAccount::class);
    }

    public function virtualCards()
    {
        return $this->hasMany(VirtualCard::class);
    }

    public function savingsPlans()
    {
        return $this->hasMany(SavingsPlan::class);
    }

    public function amlAlerts()
    {
        return $this->hasMany(AmlAlert::class);
    }

    public function kycVerifications()
    {
        return $this->hasMany(KycVerification::class);
    }

    public static function generateReferralCode(string $username): string
    {
        $base = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $username));
        $base = substr($base, 0, 6) ?: 'USER';

        do {
            $code = $base . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
        } while (self::where('referral_code', $code)->exists());

        return $code;
    }
}
