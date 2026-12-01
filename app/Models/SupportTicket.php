<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $reference
 * @property int $user_id
 * @property string $category
 * @property string $subject
 * @property string|null $transaction_reference
 * @property string $status
 * @property int|null $assigned_admin_id
 */
class SupportTicket extends Model
{
    public const OPEN = 'open';           // waiting for support
    public const ANSWERED = 'answered';   // support replied, waiting for the customer
    public const RESOLVED = 'resolved';
    public const CLOSED = 'closed';

    public const ACTIVE = [self::OPEN, self::ANSWERED];

    protected $fillable = [
        'reference', 'user_id', 'category', 'subject', 'transaction_reference', 'status',
        'assigned_admin_id', 'last_customer_message_at', 'last_admin_message_at', 'resolved_at',
    ];

    protected $appends = ['category_label'];

    protected function casts(): array
    {
        return [
            'last_customer_message_at' => 'datetime',
            'last_admin_message_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public static function newReference(): string
    {
        do {
            $reference = 'SVT-' . strtoupper(Str::random(6));
        } while (self::where('reference', $reference)->exists());

        return $reference;
    }

    public function getCategoryLabelAttribute(): string
    {
        return config("support.categories.{$this->category}") ?? $this->category;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function messages()
    {
        return $this->hasMany(SupportTicketMessage::class)->orderBy('id');
    }

    public function assignedAdmin()
    {
        return $this->belongsTo(Admin::class, 'assigned_admin_id');
    }
}
