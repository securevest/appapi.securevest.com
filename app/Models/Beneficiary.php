<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $account_number
 * @property string $account_name
 * @property string $bank_name
 * @property string|null $bank_code
 * @property bool $is_favorite
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereAccountName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereAccountNumber($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereBankCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereBankName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereIsFavorite($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereLastUsedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Beneficiary whereUserId($value)
 * @mixin \Eloquent
 */
class Beneficiary extends Model
{
    protected $fillable = [
        'user_id', 'account_number', 'account_name', 'bank_name',
        'bank_code', 'is_favorite', 'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'is_favorite' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}