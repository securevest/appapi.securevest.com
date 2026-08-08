<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountStatusLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'status',
        'reason',
        'notes',
        'changed_by',
        'is_system_generated',
        'effective_at',
        'lifted_at',
    ];

    protected function casts(): array
    {
        return [
            'is_system_generated' => 'boolean',
            'effective_at' => 'datetime',
            'lifted_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}