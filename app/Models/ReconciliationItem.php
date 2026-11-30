<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A customer whose wallet did not match VFD in a run.
 *
 *   difference   nothing was in flight: needs finance to explain and fix
 *   in_progress  something was still waiting for the bank; usually clears itself
 *   unreachable  VFD did not answer for this account
 */
class ReconciliationItem extends Model
{
    public const DIFFERENCE = 'difference';
    public const IN_PROGRESS = 'in_progress';
    public const UNREACHABLE = 'unreachable';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'wallet_balance' => 'decimal:2',
            'vfd_balance' => 'decimal:2',
            'difference' => 'decimal:2',
            'in_flight' => 'array',
            'is_new' => 'boolean',
            'froze_wallet' => 'boolean',
            'resolved_at' => 'datetime',
        ];
    }

    public function run()
    {
        return $this->belongsTo(ReconciliationRun::class, 'reconciliation_run_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function resolvedBy()
    {
        return $this->belongsTo(Admin::class, 'resolved_by_admin_id');
    }
}
