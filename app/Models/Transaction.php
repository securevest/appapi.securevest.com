<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
    'reference', 'user_id', 'transaction_category_id', 'merchant_id', 'beneficiary_id',
    'recipient_user_id', 'sender_user_id',
    'type', 'channel', 'currency', 'amount', 'fee', 'total_amount',
    'ngn_balance_before', 'ngn_balance_after', 'usd_balance_before', 'usd_balance_after',
    'status', 'failure_reason', 'initiated_at', 'completed_at',
    'provider', 'provider_reference', 'provider_response',
    'narration', 'ip_address', 'device_id', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'fee' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'ngn_balance_before' => 'decimal:2',
            'ngn_balance_after' => 'decimal:2',
            'usd_balance_before' => 'decimal:2',
            'usd_balance_after' => 'decimal:2',
            'provider_response' => 'array',
            'metadata' => 'array',
            'initiated_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function category()
    {
        return $this->belongsTo(TransactionCategory::class, 'transaction_category_id');
    }

    public function merchant()
    {
        return $this->belongsTo(Merchant::class);
    }

    public function beneficiary()
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function device()
    {
        return $this->belongsTo(Device::class);
    }

    public function recipientUser()
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function senderUser()
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

}