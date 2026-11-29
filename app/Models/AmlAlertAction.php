<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only history of decisions on an AML alert.
 */
class AmlAlertAction extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'aml_alert_id', 'admin_id', 'admin_email',
        'from_status', 'to_status', 'notes', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('AML alert history cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('AML alert history cannot be deleted.'));
    }

    public function alert()
    {
        return $this->belongsTo(AmlAlert::class, 'aml_alert_id');
    }

    public function admin()
    {
        return $this->belongsTo(Admin::class);
    }
}