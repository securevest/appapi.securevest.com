<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One support contact detail (email, phone, whatsapp, hours). */
class SupportSetting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'updated_by_admin_id'];

    public function updatedBy()
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }
}
