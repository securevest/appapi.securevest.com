<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Daily limits and maximum balances per KYC tier, set by admins. Labels and
 * allowed ranges live in App\Support\SettingRules (group "limits").
 */
class TierLimitSetting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['value', 'updated_by_admin_id'];

    protected function casts(): array
    {
        return ['value' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Tier limits cannot be deleted.'));
    }
}
