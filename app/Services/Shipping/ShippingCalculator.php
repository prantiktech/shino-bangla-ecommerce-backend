<?php

namespace App\Services\Shipping;

use App\Enums\ShippingRateBasis;
use App\Models\ProductShippingCharge;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use Illuminate\Support\Facades\DB;

/**
 * Works out the delivery charge for an order.
 *
 * The address's district decides the zone; a store that has not divided the
 * country up yet can mark one zone as the default, which then covers
 * everywhere. A zone charges a flat rate, by total weight, or by order value.
 * `free_above` waives the charge on large enough orders. A product can carry
 * its own charge for a zone (heavy items), which is added on top.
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
     * A product with its own charge for this zone pays that charge - times
     * the quantity, or once, as set on the product - and is left out of the
     * zone's normal rate. The rest of the cart pays the normal rate as usual;
     * the two are added. `free_above` is judged on the whole order and waives
     * only the normal part: a product's own charge always applies.
     *
     * @param  list<array{product_id: int, quantity: int, weight_grams: int, value: int}>  $lines  `value` is the line's worth after its share of any discount
     * @return array{zone_id: int, zone_name: string, charge: int, free_applied: bool, delivery_days_min: int|null, delivery_days_max: int|null, standard_charge: int, product_charges: list<array{product_id: int, name: string, quantity: int, charge: int}>}
     */
    public function quote(ShippingZone $zone, array $lines): array
    {
        $own = $this->ownCharges($zone, array_values(array_unique(array_column($lines, 'product_id'))));

        $productCharges = [];
        $orderValue = 0;
        $standardValue = 0;
        $standardWeight = 0;
        $hasStandardLines = false;

        foreach ($lines as $line) {
            $orderValue += $line['value'];
            $charge = $own[$line['product_id']] ?? null;

            if ($charge === null) {
                $hasStandardLines = true;
                $standardValue += $line['value'];
                $standardWeight += $line['weight_grams'];

                continue;
            }

            $key = $line['product_id'];
            $productCharges[$key] ??= ['product_id' => $key, 'name' => $charge->product->name ?? '', 'quantity' => 0, 'charge' => 0];
            $productCharges[$key]['quantity'] += $line['quantity'];
        }

        foreach ($productCharges as $key => $entry) {
            $charge = $own[$key];
            $perPiece = $charge->product === null || $charge->product->shipping_charge_per_piece;
            $productCharges[$key]['charge'] = $perPiece ? $charge->charge * $entry['quantity'] : $charge->charge;
        }

        $standard = $hasStandardLines ? $this->rateCharge($zone, $standardValue, $standardWeight) : 0;
        $free = $zone->free_above !== null && $orderValue >= $zone->free_above;
        $standardCharge = $free ? 0 : $standard;
        $productCharges = array_values($productCharges);

        return [
            'zone_id' => $zone->id,
            'zone_name' => $zone->name,
            'charge' => $standardCharge + array_sum(array_column($productCharges, 'charge')),
            'free_applied' => $free && $standard > 0,
            'delivery_days_min' => $zone->delivery_days_min,
            'delivery_days_max' => $zone->delivery_days_max,
            'standard_charge' => $standardCharge,
            'product_charges' => $productCharges,
        ];
    }

    /**
     * This zone's own charges for the given products, keyed by product id.
     *
     * @param  list<int>  $productIds
     * @return array<int, ProductShippingCharge>
     */
    protected function ownCharges(ShippingZone $zone, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return ProductShippingCharge::query()
            ->where('shipping_zone_id', $zone->id)
            ->whereIn('product_id', $productIds)
            ->with('product:id,name,shipping_charge_per_piece')
            ->get()
            ->keyBy('product_id')
            ->all();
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
