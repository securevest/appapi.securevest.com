<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CardRequest extends Model
{
    protected $fillable = [
        'user_id', 'card_type', 'currency', 'scheme',
        'delivery_address', 'delivery_city', 'delivery_state',
        'fee', 'transaction_id', 'status', 'admin_notes',
        'fulfilled_by', 'fulfilled_at', 'sudo_card_id', 'masked_pan',
    ];

    protected function casts(): array
    {
        return [
            'fee' => 'decimal:2',
            'fulfilled_at' => 'datetime',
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

    public function fulfilledBy()
    {
        return $this->belongsTo(Admin::class, 'fulfilled_by');
    }
}