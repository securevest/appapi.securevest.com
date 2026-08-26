<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $icon
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Transaction> $transactions
 * @property-read int|null $transactions_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereIcon($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereSlug($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TransactionCategory whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class TransactionCategory extends Model
{
    protected $fillable = ['name', 'slug', 'icon', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class, 'transaction_category_id');
    }
}