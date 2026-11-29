<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One real money movement at VFD. Written BEFORE the VFD call, so a row with
 * no answer yet means "sent or about to be sent, outcome unknown", never
 * "nothing happened".
 */
class VfdTransfer extends Model
{
    // direction
    public const DEBIT_TO_POOL    = 'debit_to_pool';    // customer VFD account -> SecureVest corporate account
    public const CREDIT_FROM_POOL = 'credit_from_pool'; // SecureVest corporate account -> customer VFD account
    public const USER_TO_USER     = 'user_to_user';
    public const USER_TO_BANK     = 'user_to_bank';

    // transfer_kind
    public const INTRA = 'intra';
    public const INTER = 'inter';

    // status
    public const PENDING    = 'pending';
    public const SUCCESSFUL = 'successful';
    public const FAILED     = 'failed';

    protected $fillable = [
        'user_id',
        'reference',
        'direction',
        'transfer_kind',
        'purpose',
        'from_account',
        'to_account',
        'to_bank_code',
        'to_name',
        'amount',
        'status',
        'failure_reason',
        'vfd_code',
        'vfd_reference',
        'session_id',
        'narration',
        'response',
        'check_attempts',
        'last_checked_at',
        'stale_alerted_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'amount'           => 'decimal:2',
            'response'         => 'array',
            'check_attempts'   => 'integer',
            'last_checked_at'  => 'datetime',
            'stale_alerted_at' => 'datetime',
            'completed_at'     => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isSuccessful(): bool
    {
        return $this->status === self::SUCCESSFUL;
    }

    public function isFailed(): bool
    {
        return $this->status === self::FAILED;
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}