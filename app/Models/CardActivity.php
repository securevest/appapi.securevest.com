<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A charge, decline or refund on a dollar card, as reported by Swychr. */
class CardActivity extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'occurred_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function card()
    {
        return $this->belongsTo(VirtualCard::class, 'virtual_card_id');
    }

    /** declined | refund | charge, from Swychr's type and status. */
    public function kind(): string
    {
        $status = strtolower((string) $this->status);
        $type = strtolower((string) $this->type);

        if (str_contains($status, 'declin') || str_contains($status, 'fail') || str_contains($status, 'reject')) {
            return 'declined';
        }

        if (str_contains($type, 'refund') || str_contains($type, 'revers') || str_contains($type, 'credit')) {
            return 'refund';
        }

        return 'charge';
    }
}
