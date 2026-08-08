<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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