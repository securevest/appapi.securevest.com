<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * On/off switches controlled by super admins in the dashboard.
 *
 * @property string $key
 * @property bool $enabled
 * @property string|null $reason
 * @property int|null $updated_by_admin_id
 */
class SystemSwitch extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['enabled', 'reason', 'updated_by_admin_id'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('System switches cannot be deleted.'));
    }

    public function updatedBy()
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }
}
