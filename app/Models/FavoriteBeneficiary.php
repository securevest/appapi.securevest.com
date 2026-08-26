<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $beneficiary_id
 * @property int|null $favorite_user_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Beneficiary|null $beneficiary
 * @property-read \App\Models\User|null $favoriteUser
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereBeneficiaryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereFavoriteUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|FavoriteBeneficiary whereUserId($value)
 * @mixin \Eloquent
 */
class FavoriteBeneficiary extends Model
{
    protected $fillable = ['user_id', 'beneficiary_id', 'favorite_user_id'];

    public function beneficiary()
    {
        return $this->belongsTo(Beneficiary::class);
    }

    public function favoriteUser()
    {
        return $this->belongsTo(User::class, 'favorite_user_id');
    }
}