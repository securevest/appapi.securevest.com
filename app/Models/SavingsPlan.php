<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SavingsPlan extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id', 'type', 'title', 'category', 'description', 'icon', 'currency',
        'saved_amount', 'interest_earned',
        'target_amount', 'target_date', 'frequency', 'contribution_amount',
        'next_contribution_date', 'auto_debit', 'custom_deduction_time', 'deduction_time',
        'principal_amount', 'interest_rate', 'interest_disabled', 'tenure_days', 'start_date',
        'maturity_date', 'early_withdrawal_penalty_rate', 'auto_renew',
        'is_locked', 'status', 'completed_at', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'saved_amount' => 'decimal:2',
            'interest_earned' => 'decimal:2',
            'target_amount' => 'decimal:2',
            'contribution_amount' => 'decimal:2',
            'principal_amount' => 'decimal:2',
            'interest_rate' => 'decimal:2',
            'early_withdrawal_penalty_rate' => 'decimal:2',
            'target_date' => 'date',
            'next_contribution_date' => 'date',
            'start_date' => 'date',
            'maturity_date' => 'date',
            'deduction_time' => 'datetime:H:i',
            'auto_debit' => 'boolean',
            'custom_deduction_time' => 'boolean',
            'auto_renew' => 'boolean',
            'interest_disabled' => 'boolean',
            'is_locked' => 'boolean',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function getProgressAttribute(): float
    {
        if ($this->type === 'target' && $this->target_amount > 0) {
            return min(1, $this->saved_amount / $this->target_amount);
        }

        if ($this->type === 'fixed' && $this->start_date && $this->maturity_date) {
            $total = $this->start_date->diffInDays($this->maturity_date);
            $elapsed = $this->start_date->diffInDays(now());
            return $total > 0 ? min(1, max(0, $elapsed / $total)) : 0;
        }

        return 1.0;
    }
}