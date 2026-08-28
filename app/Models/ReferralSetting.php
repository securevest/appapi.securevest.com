<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReferralSetting extends Model
{
    protected $fillable = ['key', 'value', 'description', 'updated_by'];

    public function updatedBy()
    {
        return $this->belongsTo(Admin::class, 'updated_by');
    }
}