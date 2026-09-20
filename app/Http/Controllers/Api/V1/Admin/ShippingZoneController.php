<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreShippingZoneRequest;
use App\Http\Requests\Api\V1\Admin\UpdateShippingZoneRequest;
use App\Http\Resources\Api\V1\Admin\ShippingZoneResource;
use App\Models\ShippingZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Delivery zones: which districts each covers and what it charges.
 */
class ShippingZoneController extends Controller
{
    protected const array ATTRIBUTES = [
        'name', 'type', 'rate_basis', 'free_above', 'delivery_days_min', 'delivery_days_max',
        'is_default', 'is_active', 'sort_order',
    ];

    /**
     * Every zone with its districts and charges. Requires `shipping.view`.
     */
    public function index(): AnonymousResourceCollection
    {
        $zones = ShippingZone::query()->with(['rates', 'locations:id,name'])->orderBy('sort_order')->orderBy('name')->get();

        return ShippingZoneResource::collection($zones);
    }

    /**
     * One zone. Requires `shipping.view`.
     */
    public function show(ShippingZone $shippingZone): ShippingZoneResource
    {
        return new ShippingZoneResource($shippingZone->load(['rates', 'locations:id,name']));
    }

    /**
     * Create a zone. Requires `shipping.update`.
     */
    public function store(StoreShippingZoneRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $zone = $this->save(new ShippingZone, $data);

        return ShippingZoneResource::make($zone->load(['rates', 'locations:id,name']))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Edit a zone. Requires `shipping.update`. Sending `rates` or
     * `location_ids` replaces them entirely.
     */
    public function update(UpdateShippingZoneRequest $request, ShippingZone $shippingZone): ShippingZoneResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        return new ShippingZoneResource($this->save($shippingZone, $data)->load(['rates', 'locations:id,name']));
    }

    /**
     * Delete a zone. Requires `shipping.update`. Addresses it covered fall
     * back to the default zone.
     */
    public function destroy(ShippingZone $shippingZone): JsonResponse
    {
        $shippingZone->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function save(ShippingZone $zone, array $data): ShippingZone
    {
        return DB::transaction(function () use ($zone, $data): ShippingZone {
            $zone->fill(Arr::only($data, self::ATTRIBUTES))->save();

            // Only one zone can be the default, or an address would have two
            // answers for what delivery costs.
            if (($data['is_default'] ?? false) === true) {
                ShippingZone::query()->whereKeyNot($zone->id)->update(['is_default' => false]);
            }

            if (array_key_exists('location_ids', $data)) {
                $zone->locations()->sync((array) $data['location_ids']);
            }

            if (array_key_exists('rates', $data)) {
                $zone->rates()->delete();

                foreach ((array) $data['rates'] as $rate) {
                    $zone->rates()->create(Arr::only((array) $rate, ['range_from', 'range_to', 'charge', 'per_extra_kg']));
                }
            }

            return $zone->refresh();
        });
    }
}
