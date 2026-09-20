<?php

namespace App\Models;

use App\Enums\ShippingRateBasis;
use App\Enums\ShippingZoneType;
use App\Models\Concerns\LogsAdminChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A delivery area and what it charges. Money in poisha.
 *
 * @property int $id
 * @property string $name
 * @property ShippingZoneType $type
 * @property ShippingRateBasis $rate_basis
 * @property int|null $free_above
 * @property int|null $delivery_days_min
 * @property int|null $delivery_days_max
 * @property bool $is_default
 * @property bool $is_active
 * @property int $sort_order
 */
#[Fillable([
    'name', 'type', 'rate_basis', 'free_above', 'delivery_days_min', 'delivery_days_max',
    'is_default', 'is_active', 'sort_order',
])]
class ShippingZone extends Model
{
    use LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => 'custom',
        'rate_basis' => 'flat',
        'is_default' => false,
        'is_active' => true,
        'sort_order' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ShippingZoneType::class,
            'rate_basis' => ShippingRateBasis::class,
            'free_above' => 'integer',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ShippingRate, $this>
     */
    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class)->orderBy('range_from');
    }

    /**
     * The districts (or divisions) this zone delivers to.
     *
     * @return BelongsToMany<Location, $this>
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'shipping_zone_locations');
    }
}
