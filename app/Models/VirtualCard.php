<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A customer's USD virtual card at Swychr. The full card number and CVV are
 * never stored: they are fetched live, after the PIN, when the customer asks.
 */
class VirtualCard extends Model
{
    public const ACTIVE = 'active';
    public const FROZEN = 'frozen';
    public const TERMINATED = 'terminated';

    protected $guarded = ['id'];

    protected $hidden = ['provider'];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'balance_updated_at' => 'datetime',
            'terminated_at' => 'datetime',
            'frozen_by_admin_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }

    public function isFrozen(): bool
    {
        return $this->status === self::FROZEN;
    }

    public function isTerminated(): bool
    {
        return $this->status === self::TERMINATED;
    }
}
