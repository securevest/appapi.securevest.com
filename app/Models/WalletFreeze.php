<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A wallet frozen because it held more than its VFD account. Lifted only by compliance. */
class WalletFreeze extends Model
{
    public const SOURCE_RECONCILIATION = 'reconciliation';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'wallet_balance' => 'decimal:2',
            'vfd_balance' => 'decimal:2',
            'frozen_at' => 'datetime',
            'unfrozen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function unfrozenBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'unfrozen_by_admin_id');
    }

    public function isActive(): bool
    {
        return $this->unfrozen_at === null;
    }
}
