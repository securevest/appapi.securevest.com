<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
/**
 * @property int $id
 * @property string $category
 * @property string $name
 * @property string $code
 * @property string|null $logo_url
 * @property array<array-key, mixed>|null $meta
 * @property array<array-key, mixed>|null $external_reference
 * @property bool $is_active
 * @property int $sort_order
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\BillPlan> $plans
 * @property-read int|null $plans_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereCategory($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereCode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereExternalReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereLogoUrl($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereMeta($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereSortOrder($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|BillProvider whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class BillProvider extends Model
{
    protected $fillable = ['category', 'name', 'code', 'logo_url', 'meta', 'external_reference', 'is_active', 'sort_order'];
    protected function casts(): array
    {
        return ['meta' => 'array', 'external_reference' => 'array', 'is_active' => 'boolean'];
    }
    public function plans()
    {
        return $this->hasMany(BillPlan::class)->where('is_active', true)->orderBy('sort_order');
    }
}