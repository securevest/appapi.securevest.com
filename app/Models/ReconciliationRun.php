<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReconciliationRun extends Model
{
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';

    public const SCOPE_ALL = 'all';
    public const SCOPE_ACTIVE = 'active';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'total_wallet_ngn' => 'decimal:2',
            'total_vfd_ngn' => 'decimal:2',
            'corporate_balance' => 'decimal:2',
            'savings_liability' => 'decimal:2',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function items()
    {
        return $this->hasMany(ReconciliationItem::class);
    }

    public function startedBy()
    {
        return $this->belongsTo(Admin::class, 'started_by_admin_id');
    }
}
