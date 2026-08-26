<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $bank_name
 * @property string $bank_code
 * @property string $account_number
 * @property string $account_name
 * @property string $provider
 * @property string|null $provider_reference
 * @property array<array-key, mixed>|null $provider_response
 * @property string $status
 * @property string|null $failure_reason
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereAccountName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereAccountNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereBankCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereBankName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereFailureReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereProvider($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereProviderReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereProviderResponse($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VirtualAccount whereUserId($value)
 * @mixin \Eloquent
 */
class VirtualAccount extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'bank_name', 'bank_code', 'account_number', 'account_name',
        'provider', 'provider_reference', 'provider_response', 'status', 'failure_reason',
    ];

    protected function casts(): array
    {
        return [
            'provider_response' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}