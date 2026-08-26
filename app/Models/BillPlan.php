<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $bill_provider_id
 * @property string $name
 * @property string|null $validity
 * @property numeric $price
 * @property array<array-key, mixed>|null $external_reference
 * @property bool $is_active
 * @property int $sort_order
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\BillProvider|null $provider
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereBillProviderId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereExternalReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan wherePrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereSortOrder($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillPlan whereValidity($value)
 * @mixin \Eloquent
 */
class BillPlan extends Model
{
    
    protected $fillable = ['bill_provider_id', 'name', 'validity', 'price', 'external_reference', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'external_reference' => 'array', 'is_active' => 'boolean'];
    }

    public function provider()
    {
        return $this->belongsTo(BillProvider::class);
    }
}