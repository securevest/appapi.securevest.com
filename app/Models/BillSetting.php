<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Bill settings set by finance. Labels and allowed ranges live in
 * App\Support\SettingRules (group "bills").
 */
class BillSetting extends Model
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
        static::deleting(fn () => throw new \LogicException('Bill settings cannot be deleted.'));
    }
}
