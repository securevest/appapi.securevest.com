<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sanctions-screening decision by the MLCO. Append-only.
 *
 * @property int $id
 * @property int $user_id
 * @property int $admin_id
 * @property string $admin_name
 * @property string $admin_email
 * @property string $outcome
 * @property string $decision
 * @property string $previous_status
 * @property array $lists_checked
 * @property array $customer_snapshot
 * @property string|null $notes
 * @property string|null $evidence_reference
 * @property string|null $ip_address
 * @property \Illuminate\Support\Carbon $created_at
 */
class SanctionsScreening extends Model
{
    public const OUTCOMES = ['clear', 'potential_match', 'confirmed_match'];
    public const DECISIONS = ['approved', 'rejected'];

    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'admin_id',
        'admin_name',
        'admin_email',
        'outcome',
        'decision',
        'previous_status',
        'lists_checked',
        'customer_snapshot',
        'notes',
        'evidence_reference',
        'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'lists_checked' => 'array',
            'customer_snapshot' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Sanctions screening records cannot be changed.'));
        static::deleting(fn () => throw new \LogicException('Sanctions screening records cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}