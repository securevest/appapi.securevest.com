<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One Naira <-> dollar conversion.
 *
 *   reserved   source currency taken from the wallet; waiting for VFD
 *   completed  VFD confirmed; the other currency credited
 *   reversed   VFD refused (or it was never sent); source currency returned
 */
class CurrencyConversion extends Model
{
    public const RESERVED = 'reserved';
    public const COMPLETED = 'completed';
    public const REVERSED = 'reversed';

    public const NGN_TO_USD = 'ngn_to_usd';
    public const USD_TO_NGN = 'usd_to_ngn';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'ngn_amount' => 'decimal:2',
            'usd_amount' => 'decimal:2',
            'rate' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
