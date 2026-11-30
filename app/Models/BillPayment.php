<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One bill: airtime, data, electricity or cable TV.
 *
 *   charging        wallet debited; VFD move (customer -> corporate) in progress
 *   reserved        VFD did not confirm in time; the bill was NOT bought.
 *                   When VFD answers, the money goes back.
 *   charged         money taken; buying from the provider
 *   completed       delivered
 *   refund_pending  the provider refused; the Naira is going back from the corporate account
 *   reversed        given back to the wallet
 *   review          the provider's answer was unclear. Never refunded automatically:
 *                   an admin checks the provider and records what happened.
 *
 * @property int $id
 * @property int $user_id
 * @property int $transaction_id
 * @property string|null $reference
 * @property string $type
 * @property string $provider
 * @property int|null $bill_provider_id
 * @property string $recipient
 * @property string|null $customer_name
 * @property string|null $plan_name
 * @property string|null $plan_code
 * @property string|null $meter_type
 * @property string $amount
 * @property string|null $cost_price
 * @property string|null $profit
 * @property string $status
 * @property string|null $provider_reference
 * @property string|null $token
 * @property array|null $provider_response
 * @property string|null $vfd_reference
 * @property string|null $refund_vfd_reference
 * @property int $refund_attempts
 * @property int|null $reversal_transaction_id
 * @property string|null $failure_reason
 * @property int|null $reviewed_by_admin_id
 * @property string|null $review_notes
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class BillPayment extends Model
{
    public const CHARGING = 'charging';
    public const RESERVED = 'reserved';
    public const CHARGED = 'charged';
    public const COMPLETED = 'completed';
    public const REFUND_PENDING = 'refund_pending';
    public const REVERSED = 'reversed';
    public const REVIEW = 'review';

    public const TYPES = ['airtime', 'data', 'electricity', 'cable'];

    protected $fillable = [
        'user_id', 'transaction_id', 'reference', 'type', 'provider', 'bill_provider_id',
        'recipient', 'customer_name', 'plan_name', 'plan_code', 'meter_type',
        'amount', 'cost_price', 'profit', 'status', 'provider_reference', 'token',
        'provider_response', 'vfd_reference',
    ];

    protected $hidden = ['provider_response'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'profit' => 'decimal:2',
            'provider_response' => 'array',
            'refund_attempts' => 'integer',
            'reviewed_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Bill payments cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function billProvider(): BelongsTo
    {
        return $this->belongsTo(BillProvider::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by_admin_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::CHARGING, self::RESERVED, self::CHARGED, self::REFUND_PENDING, self::REVIEW], true);
    }
}
