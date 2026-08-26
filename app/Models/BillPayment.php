<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property int $transaction_id
 * @property string $type
 * @property string $provider
 * @property string $recipient
 * @property string|null $plan_name
 * @property string|null $meter_type
 * @property numeric $amount
 * @property string $status
 * @property string|null $provider_reference
 * @property array<array-key, mixed>|null $provider_response
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Transaction $transaction
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereMeterType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment wherePlanName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereProvider($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereProviderReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereProviderResponse($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereRecipient($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereTransactionId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPayment whereUserId($value)
 * @mixin \Eloquent
 */
class BillPayment extends Model
{
    protected $fillable = [
        'user_id', 'transaction_id', 'type', 'provider', 'recipient',
        'plan_name', 'meter_type', 'amount', 'status',
        'provider_reference', 'provider_response',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'provider_response' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }
}