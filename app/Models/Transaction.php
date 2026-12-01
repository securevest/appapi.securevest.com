<?php

namespace App\Models;

use App\Observers\TransactionObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $reference
 * @property int $user_id
 * @property int|null $transaction_category_id
 * @property int|null $merchant_id
 * @property int|null $beneficiary_id
 * @property int|null $recipient_user_id
 * @property int|null $sender_user_id
 * @property string $type
 * @property string $channel
 * @property string $currency
 * @property numeric $amount
 * @property numeric $fee
 * @property numeric $total_amount
 * @property numeric $ngn_balance_before
 * @property numeric $ngn_balance_after
 * @property numeric $usd_balance_before
 * @property numeric $usd_balance_after
 * @property string $status
 * @property string|null $failure_reason
 * @property \Illuminate\Support\Carbon $initiated_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property string|null $provider
 * @property string|null $provider_reference
 * @property array<array-key, mixed>|null $provider_response
 * @property string|null $previous_hash
 * @property string|null $hash
 * @property string|null $narration
 * @property string|null $ip_address
 * @property int|null $device_id
 * @property array<array-key, mixed>|null $metadata
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Beneficiary|null $beneficiary
 * @property-read \App\Models\TransactionCategory|null $category
 * @property-read \App\Models\Device|null $device
 * @property-read \App\Models\Merchant|null $merchant
 * @property-read \App\Models\User|null $recipientUser
 * @property-read \App\Models\User|null $senderUser
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereBeneficiaryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereChannel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereCompletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereDeviceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereFailureReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereFee($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereInitiatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereIpAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereMerchantId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereMetadata($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereNarration($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereNgnBalanceAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereNgnBalanceBefore($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction wherePreviousHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereProvider($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereProviderReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereProviderResponse($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereRecipientUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereSenderUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereTotalAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereTransactionCategoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereUsdBalanceAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereUsdBalanceBefore($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Transaction whereUserId($value)
 * @mixin \Eloquent
 */
#[ObservedBy([TransactionObserver::class])]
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
