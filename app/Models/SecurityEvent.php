<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A security event about a customer (user_id) or an admin account (admin_id).
 */
class SecurityEvent extends Model
{
    protected $fillable = [
        'user_id', 'admin_id', 'device_id', 'type', 'ip_address', 'description',
        'reviewed', 'reviewed_by', 'reviewed_at', 'review_notes',
    ];

    protected function casts(): array
    {
        return [
            'reviewed' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function admin()
    {
        return $this->belongsTo(Admin::class);
    }

    public function device()
    {
        return $this->belongsTo(Device::class);
    }

    public function reviewedBy()
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }
}
