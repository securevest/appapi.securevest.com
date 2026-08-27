<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CardSetting extends Model
{
    protected $fillable = ['key', 'value', 'type', 'description', 'updated_by'];

    public function updatedBy()
    {
        return $this->belongsTo(Admin::class, 'updated_by');
    }
}