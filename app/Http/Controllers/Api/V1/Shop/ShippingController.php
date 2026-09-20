<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Enums\LocationLevel;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Models\Location;
use App\Models\ShippingZone;
use Illuminate\Http\Request;

/**
 * Where the store delivers and what it charges, for the checkout screens.
 */
class ShippingController extends Controller
{
    /**
     * Divisions, or the districts of one (`parent_id`). Districts are what an
     * address and a delivery zone are keyed on.
     */
    public function locations(Request $request): CatalogArrayResource
    {
        $locations = Location::query()
            ->when(
                $request->filled('parent_id'),
                fn ($query) => $query->where('parent_id', $request->integer('parent_id')),
                static fn ($query) => $query->where('level', LocationLevel::Division),
            )
            ->orderBy('name')
            ->get(['id', 'parent_id', 'level', 'name', 'name_bn']);

        $data = [];

        foreach ($locations as $location) {
            $data[] = [
                'id' => $location->id,
                'parent_id' => $location->parent_id,
                'level' => $location->level->value,
                'name' => $location->name,
                'name_bn' => $location->name_bn,
            ];
        }

        return new CatalogArrayResource($data);
    }

    /**
     * The delivery zones on offer, with what each charges and how long it
     * takes. Charges in poisha.
     */
    public function zones(): CatalogArrayResource
    {
        $zones = ShippingZone::query()
            ->where('is_active', true)
            ->with(['rates', 'locations:id,name'])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $data = [];

        foreach ($zones as $zone) {
            $rates = [];

            foreach ($zone->rates as $rate) {
                $rates[] = [
                    'from' => $rate->range_from,
                    'to' => $rate->range_to,
                    'charge' => $rate->charge,
                    'per_extra_kg' => $rate->per_extra_kg,
                ];
            }

            $data[] = [
                'id' => $zone->id,
                'name' => $zone->name,
                'type' => $zone->type->value,
                'rate_basis' => $zone->rate_basis->value,
                'free_above' => $zone->free_above,
                'delivery_days_min' => $zone->delivery_days_min,
                'delivery_days_max' => $zone->delivery_days_max,
                'districts' => $zone->locations->pluck('name')->all(),
                'rates' => $rates,
            ];
        }

        return new CatalogArrayResource($data);
    }
}
