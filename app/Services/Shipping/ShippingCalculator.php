<?php

namespace App\Services\Shipping;

use App\Enums\ShippingRateBasis;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use Illuminate\Support\Facades\DB;

/**
 * Works out the delivery charge for an order.
 *
 * The address's district decides the zone; a store that has not divided the
 * country up yet can mark one zone as the default, which then covers
 * everywhere. A zone charges a flat rate, by total weight, or by order value.
 * `free_above` waives the charge on large enough orders.
 *
 * Money in poisha, weight in grams.
 */
class ShippingCalculator
{
    /**
     * The zone a delivery address falls in: the one covering that district,
     * or the default zone.
     */
    public function zoneFor(?int $locationId): ?ShippingZone
    {
        $zone = $locationId === null ? null : ShippingZone::query()
            ->where('is_active', true)
            ->whereIn('id', DB::table('shipping_zone_locations')->where('location_id', $locationId)->select('shipping_zone_id'))
            ->with('rates')
            ->first();

        return $zone ?? ShippingZone::query()->where('is_active', true)->where('is_default', true)->with('rates')->first();
    }

    /**
     * What delivery costs, and how long it takes.
     *
     * @return array{zone_id: int, zone_name: string, charge: int, free_applied: bool, delivery_days_min: int|null, delivery_days_max: int|null}
     */
    public function quote(ShippingZone $zone, int $subtotal, int $weightGrams): array
    {
        $charge = $this->rateCharge($zone, $subtotal, $weightGrams);
        $free = $zone->free_above !== null && $subtotal >= $zone->free_above;

        return [
            'zone_id' => $zone->id,
            'zone_name' => $zone->name,
            'charge' => $free ? 0 : $charge,
            'free_applied' => $free && $charge > 0,
            'delivery_days_min' => $zone->delivery_days_min,
            'delivery_days_max' => $zone->delivery_days_max,
        ];
    }

    /**
     * The band that applies, plus any per-kilo charge above where that band
     * starts: a row "from 1 kg, ৳100, +৳20/kg" charges ৳160 for 3.5 kg.
     */
    protected function rateCharge(ShippingZone $zone, int $subtotal, int $weightGrams): int
    {
        $measure = match ($zone->rate_basis) {
            ShippingRateBasis::Weight => $weightGrams,
            ShippingRateBasis::OrderValue => $subtotal,
            ShippingRateBasis::Flat => 0,
        };

        $rate = $zone->rates
            ->first(static fn (ShippingRate $rate): bool => $measure >= $rate->range_from
                && ($rate->range_to === null || $measure <= $rate->range_to));

        if ($rate === null) {
            return 0;
        }

        $charge = $rate->charge;

        if ($zone->rate_basis === ShippingRateBasis::Weight && $rate->per_extra_kg !== null && $weightGrams > $rate->range_from) {
            $charge += (int) ceil(($weightGrams - $rate->range_from) / 1000) * $rate->per_extra_kg;
        }

        return $charge;
    }
}
