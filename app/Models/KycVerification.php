<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only evidence of KYC checks.
 */
class KycVerification extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'step', 'outcome', 'provider', 'provider_code',
        'score', 'message', 'meta', 'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:4',
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('KYC records cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('KYC records cannot be deleted.'));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}