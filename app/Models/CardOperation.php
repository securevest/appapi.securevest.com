<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One money operation on a card.
 *
 * Create / fund:
 *   charging        request is moving the customer's Naira at VFD right now
 *   reserved        Naira taken in the wallet; VFD has not confirmed (card NOT touched)
 *   charged         payment confirmed; the provider is being asked
 *   completed       the provider confirmed
 *   refund_pending  the provider refused after the Naira moved; sending it back from the corporate account
 *   reversed        the customer got everything back
 *   review          the provider's answer was unclear: an admin decides (never automatic)
 *
 * Withdraw:
 *   pending -> completed (dollar wallet credited) | failed (nothing moved) | review
 */
class CardOperation extends Model
{
    public const CHARGING = 'charging';
    public const RESERVED = 'reserved';
    public const CHARGED = 'charged';
    public const PENDING = 'pending';
    public const COMPLETED = 'completed';
    public const REFUND_PENDING = 'refund_pending';
    public const REVERSED = 'reversed';
    public const FAILED = 'failed';
    public const REVIEW = 'review';

    public const CREATE = 'create';
    public const FUND = 'fund';
    public const WITHDRAW = 'withdraw';

    protected $guarded = ['id'];

    protected $hidden = ['provider_response', 'vfd_reference', 'refund_vfd_reference', 'reviewed_by_admin_id'];

    protected function casts(): array
    {
        return [
            'usd_amount' => 'decimal:2',
            'usd_fee' => 'decimal:2',
            'usd_total' => 'decimal:2',
            'ngn_amount' => 'decimal:2',
            'rate' => 'decimal:2',
            'provider_response' => 'array',
            'reviewed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function card()
    {
        return $this->belongsTo(VirtualCard::class, 'virtual_card_id');
    }
}
