<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $status status after this change
 * @property string|null $reason
 * @property string|null $notes
 * @property int|null $changed_by
 * @property bool $is_system_generated
 * @property \Illuminate\Support\Carbon $effective_at
 * @property \Illuminate\Support\Carbon|null $lifted_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $changedBy
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereChangedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereEffectiveAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereIsSystemGenerated($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereLiftedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereReason($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountStatusLog whereUserId($value)
 * @mixin \Eloquent
 */
class AccountStatusLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'status',
        'reason',
        'notes',
        'changed_by',
        'is_system_generated',
        'effective_at',
        'lifted_at',
    ];

    protected function casts(): array
    {
        return [
            'is_system_generated' => 'boolean',
            'effective_at' => 'datetime',
            'lifted_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}