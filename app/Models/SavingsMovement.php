<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money moving between a customer's wallet and their savings.
 *
 *   reserved   wallet debited; waiting for VFD to confirm the move
 *   completed  plan created or credited
 *   reversed   VFD didn't move it; the amount went back to the wallet
 *   review     money reached the corporate account but the plan can't take it
 *              (for example, withdrawn in the meantime): finance must return it
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $savings_plan_id
 * @property string $reference
 * @property string $direction
 * @property string $operation
 * @property string $amount
 * @property string $narration
 * @property array|null $payload
 * @property string $status
 * @property string|null $failure_reason
 * @property int|null $wallet_transaction_id
 * @property int|null $reversal_transaction_id
 * @property \Illuminate\Support\Carbon|null $completed_at
 */
class SavingsMovement extends Model
{
    public const RESERVED  = 'reserved';
    public const COMPLETED = 'completed';
    public const REVERSED  = 'reversed';
    public const REVIEW    = 'review';

    protected $fillable = [
        'user_id',
        'savings_plan_id',
        'reference',
        'direction',
        'operation',
        'amount',
        'narration',
        'payload',
        'status',
        'wallet_transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payload' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Savings movements cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SavingsPlan::class, 'savings_plan_id');
    }
}