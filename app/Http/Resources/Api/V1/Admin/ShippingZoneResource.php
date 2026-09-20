<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\Location;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A delivery zone. Charges in poisha; weight bands in grams, value bands in
 * poisha, depending on `rate_basis`.
 *
 * @mixin ShippingZone
 */
class ShippingZoneResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type->value,
            'rate_basis' => $this->rate_basis->value,
            'free_above' => $this->free_above,
            'delivery_days_min' => $this->delivery_days_min,
            'delivery_days_max' => $this->delivery_days_max,
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
            'locations' => $this->whenLoaded('locations', fn () => $this->locations->map(
                static fn (Location $location): array => ['id' => $location->id, 'name' => $location->name],
            )->values()->all()),
            'rates' => $this->whenLoaded('rates', fn () => $this->rates->map(
                static fn (ShippingRate $rate): array => [
                    'id' => $rate->id,
                    'range_from' => $rate->range_from,
                    'range_to' => $rate->range_to,
                    'charge' => $rate->charge,
                    'per_extra_kg' => $rate->per_extra_kg,
                ],
            )->values()->all()),
        ];
    }
}
