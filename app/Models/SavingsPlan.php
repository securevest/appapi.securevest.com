<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $user_id
 * @property string $type
 * @property string $title
 * @property string|null $category
 * @property string|null $description
 * @property string|null $icon
 * @property string $currency
 * @property numeric $saved_amount
 * @property numeric $interest_earned
 * @property numeric|null $target_amount
 * @property \Illuminate\Support\Carbon|null $target_date
 * @property string|null $frequency
 * @property numeric|null $contribution_amount
 * @property \Illuminate\Support\Carbon|null $next_contribution_date
 * @property bool $auto_debit
 * @property bool $custom_deduction_time
 * @property \Illuminate\Support\Carbon|null $deduction_time
 * @property numeric|null $principal_amount
 * @property numeric|null $interest_rate
 * @property bool $interest_disabled
 * @property int|null $tenure_days
 * @property \Illuminate\Support\Carbon|null $start_date
 * @property \Illuminate\Support\Carbon|null $maturity_date
 * @property numeric|null $early_withdrawal_penalty_rate
 * @property bool $auto_renew
 * @property bool $is_locked
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read float $progress
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereAutoDebit($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereAutoRenew($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCancelledAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCategory($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCompletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereContributionAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCurrency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereCustomDeductionTime($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereDeductionTime($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereDeletedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereEarlyWithdrawalPenaltyRate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereFrequency($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereIcon($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereInterestDisabled($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereInterestEarned($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereInterestRate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereIsLocked($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereMaturityDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereNextContributionDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan wherePrincipalAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereSavedAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereStartDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereTargetAmount($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereTargetDate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereTenureDays($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereTitle($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan whereUserId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan withTrashed(bool $withTrashed = true)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsPlan withoutTrashed()
 * @mixin \Eloquent
 */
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