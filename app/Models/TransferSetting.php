<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $key
 * @property string $label
 * @property string|null $description
 * @property string $value
 * @property string $min_value
 * @property string $max_value
 * @property int|null $updated_by_admin_id
 */
class TransferSetting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['value', 'updated_by_admin_id'];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'min_value' => 'decimal:2',
            'max_value' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Transfer settings cannot be deleted.'));
    }
}