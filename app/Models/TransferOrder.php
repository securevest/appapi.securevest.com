<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An outgoing transfer and its charges.
 *
 *   status      pending -> successful | failed
 *   fee_status  not_needed | pending (to sweep to the corporate account) | swept
 *
 * @property int $id
 * @property int $user_id
 * @property string $kind
 * @property string $reference
 * @property string|null $fee_reference
 * @property int|null $transaction_id
 * @property int|null $reversal_transaction_id
 * @property int|null $recipient_user_id
 * @property int|null $recipient_transaction_id
 * @property string|null $bank_code
 * @property string|null $bank_name
 * @property string|null $account_number
 * @property string|null $account_name
 * @property string $amount
 * @property string $vfd_charge
 * @property string $stamp_duty
 * @property string $securevest_fee
 * @property string $fee_total
 * @property string $total
 * @property string|null $profit  SecureVest's earnings, set when successful
 * @property string $status
 * @property string $fee_status
 * @property int $fee_attempts
 * @property string|null $failure_reason
 * @property string|null $narration
 */
class TransferOrder extends Model
{
    public const PENDING = 'pending';
    public const SUCCESSFUL = 'successful';
    public const FAILED = 'failed';

    public const FEE_NOT_NEEDED = 'not_needed';
    public const FEE_PENDING = 'pending';
    public const FEE_SWEPT = 'swept';

    protected $fillable = [
        'user_id',
        'kind',
        'reference',
        'transaction_id',
        'recipient_user_id',
        'bank_code',
        'bank_name',
        'account_number',
        'account_name',
        'amount',
        'vfd_charge',
        'stamp_duty',
        'securevest_fee',
        'fee_total',
        'total',
        'status',
        'fee_status',
        'narration',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'vfd_charge' => 'decimal:2',
            'stamp_duty' => 'decimal:2',
            'securevest_fee' => 'decimal:2',
            'fee_total' => 'decimal:2',
            'total' => 'decimal:2',
            'profit' => 'decimal:2',
            'fee_attempts' => 'integer',
            'fee_alerted_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Transfer records cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
