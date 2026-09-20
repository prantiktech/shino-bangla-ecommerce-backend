<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One band of a zone's charges: from `range_from` up to `range_to` (grams or
 * poisha, depending on the zone's basis), costing `charge`.
 *
 * @property int $id
 * @property int $shipping_zone_id
 * @property int $range_from
 * @property int|null $range_to
 * @property int $charge
 * @property int|null $per_extra_kg
 */
#[Fillable(['range_from', 'range_to', 'charge', 'per_extra_kg'])]
class ShippingRate extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'range_from' => 'integer',
            'range_to' => 'integer',
            'charge' => 'integer',
            'per_extra_kg' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<ShippingZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(ShippingZone::class, 'shipping_zone_id');
    }
}
