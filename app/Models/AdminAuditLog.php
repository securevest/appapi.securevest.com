<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only record of admin actions. Rows can be created but never
 * updated or deleted through the application.
 */
class AdminAuditLog extends Model
{
    const UPDATED_AT = null;

    protected $fillable = [
        'admin_id',
        'admin_email',
        'admin_role',
        'action',
        'target_type',
        'target_id',
        'status_code',
        'metadata',
        'ip_address',
        'user_agent',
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
        static::updating(fn () => throw new \LogicException('Admin audit log entries cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('Admin audit log entries cannot be deleted.'));
    }

    public function admin()
    {
        return $this->belongsTo(Admin::class);
    }

    public function target()
    {
        return $this->morphTo();
    }
}