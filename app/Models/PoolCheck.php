<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The corporate account against everything SecureVest owes, once a day. */
class PoolCheck extends Model
{
    public const OK = 'ok';
    public const SHORT = 'short';
    public const DROPPING = 'dropping';
    public const UNAVAILABLE = 'unavailable';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'corporate_balance' => 'decimal:2',
            'savings_owed' => 'decimal:2',
            'usd_owed' => 'decimal:2',
            'usd_rate' => 'decimal:2',
            'usd_owed_ngn' => 'decimal:2',
            'refunds_owed' => 'decimal:2',
            'total_owed' => 'decimal:2',
            'cover' => 'decimal:2',
            'previous_balance' => 'decimal:2',
            'change_percent' => 'decimal:2',
            'emailed_at' => 'datetime',
        ];
    }
}
