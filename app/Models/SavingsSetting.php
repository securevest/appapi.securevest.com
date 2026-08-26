<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $key
 * @property string $value
 * @property string $type
 * @property string|null $description
 * @property int|null $updated_by
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Admin|null $updatedBy
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting whereKey($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting whereUpdatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SavingsSetting whereValue($value)
 * @mixin \Eloquent
 */
class SavingsSetting extends Model
{
    protected $fillable = ['key', 'value', 'type', 'description', 'updated_by'];

    public function updatedBy()
    {
        return $this->belongsTo(Admin::class, 'updated_by');
    }
}