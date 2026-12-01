<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** A banner in the home screen carousel, managed from the dashboard. */
class PromoBanner extends Model
{
    /** Where a banner can send the customer in the app. "link" opens a web page. */
    public const ACTIONS = [
        'add_money' => 'Add money',
        'send_money' => 'Send money',
        'receive' => 'Receive',
        'savings' => 'Savings',
        'airtime' => 'Airtime',
        'data' => 'Data',
        'electricity' => 'Electricity',
        'cable' => 'Cable TV',
        'cards' => 'Dollar cards',
        'refer' => 'Refer & earn',
        'history' => 'Transaction history',
        'support' => 'Customer service',
        'link' => 'A web page (link)',
    ];

    public const ICONS = ['savings', 'data', 'card', 'airtime', 'bolt', 'tv', 'send', 'gift', 'shield', 'star', 'info', 'megaphone'];

    public const TINTS = ['gold', 'green', 'red'];

    protected $fillable = [
        'title', 'body', 'icon', 'tint', 'action', 'url', 'button_label',
        'is_active', 'sort_order', 'starts_at', 'ends_at', 'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /** Switched on and inside its dates (if it has any). */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function updatedBy()
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }
}
