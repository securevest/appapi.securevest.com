<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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