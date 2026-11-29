<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Dollar rates and limits, set by finance. Labels and allowed ranges live in
 * App\Support\SettingRules (group "fx").
 */
class FxSetting extends Model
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
        static::deleting(fn () => throw new \LogicException('Dollar settings cannot be deleted.'));
    }
}
