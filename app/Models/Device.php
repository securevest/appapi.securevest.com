<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $device_id
 * @property string|null $platform
 * @property string|null $device_model
 * @property string|null $os_version
 * @property string|null $app_version
 * @property string|null $push_token
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property bool $is_trusted
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\User|null $user
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereAppVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereDeviceId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereDeviceModel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereIpAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereIsTrusted($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereLastUsedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereOsVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device wherePlatform($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device wherePushToken($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereUserAgent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Device whereUserId($value)
 * @mixin \Eloquent
 */
class Device extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'device_id',
        'platform',
        'device_model',
        'os_version',
        'app_version',
        'push_token',
        'ip_address',
        'user_agent',
        'is_trusted',
        'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'is_trusted' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}