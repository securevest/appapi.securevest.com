<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only: one row per change to a transfer charge. */
class TransferSettingChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['key', 'old_value', 'new_value', 'reason', 'admin_id', 'admin_name', 'admin_email', 'ip_address'];

    protected function casts(): array
    {
        return [
            'old_value' => 'decimal:2',
            'new_value' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Setting history cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('Setting history cannot be deleted.'));
    }
}