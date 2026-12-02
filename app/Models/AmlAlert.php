<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AmlAlert extends Model
{
    public const RULES = [
        'structuring',
        'pass_through',
        'large_transaction',
        'velocity',
        'frequency',
        'risk_rating_high', // raised by risk scoring, not by a transaction rule
        'tier_balance_exceeded', // money from another bank took the customer over their tier's maximum
    ];

    public const STATUSES = ['open', 'under_review', 'escalated', 'dismissed'];
    public const SEVERITIES = ['low', 'medium', 'high'];

    protected $fillable = [
        'user_id', 'rule', 'severity', 'window_key', 'summary', 'details',
        'status', 'reviewed_by', 'reviewed_at', 'review_notes', 'escalated_at',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'reviewed_at' => 'datetime',
            'escalated_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(Admin::class, 'reviewed_by');
    }

    public function actions()
    {
        return $this->hasMany(AmlAlertAction::class)->orderBy('id');
    }
}
