<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A genuine inward-credit notification from VFD. Stored before processing,
 * never deleted.
 *
 * @property int $id
 * @property string $reference
 * @property string|null $session_id
 * @property string $account_number
 * @property string $amount
 * @property string|null $originator_account_number
 * @property string|null $originator_account_name
 * @property string|null $originator_bank
 * @property string|null $originator_narration
 * @property string|null $vfd_timestamp
 * @property int|null $user_id
 * @property int|null $transaction_id
 * @property string $status
 * @property string|null $reason
 * @property string|null $live_balance
 * @property int $attempts
 * @property \Illuminate\Support\Carbon|null $last_attempt_at
 * @property \Illuminate\Support\Carbon|null $alerted_at
 * @property \Illuminate\Support\Carbon|null $credited_at
 * @property array $payload
 * @property string|null $ip_address
 */
class VfdInwardCredit extends Model
{
    public const RECEIVED = 'received'; // stored, not processed yet
    public const CREDITED = 'credited'; // wallet credited
    public const HELD     = 'held';     // couldn't confirm yet; retried every 5 minutes
    public const IGNORED  = 'ignored';  // SecureVest's own movement, or into the corporate account
    public const REJECTED = 'rejected'; // invalid (for example, a zero amount)

    protected $fillable = [
        'reference',
        'session_id',
        'account_number',
        'amount',
        'originator_account_number',
        'originator_account_name',
        'originator_bank',
        'originator_narration',
        'vfd_timestamp',
        'payload',
        'ip_address',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'live_balance' => 'decimal:2',
            'payload' => 'array',
            'attempts' => 'integer',
            'last_attempt_at' => 'datetime',
            'alerted_at' => 'datetime',
            'credited_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('VFD deposit records cannot be deleted.'));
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