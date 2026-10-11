<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CourierName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreShipmentRequest;
use App\Http\Resources\Api\V1\Admin\OrderResource;
use App\Models\Order;
use App\Services\Couriers\ShipmentBooker;
use App\Services\Couriers\ShipmentTracker;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sending an order with a courier, and asking where it has got to.
 */
class ShipmentController extends Controller
{
    /**
     * Book a packed order with a courier and mark it shipped. Requires
     * `orders.fulfil`.
     *
     * Refused with `ORDER_NOT_SHIPPABLE` unless the order is packed and not
     * already booked, `COURIER_UNAVAILABLE` if the courier is switched off,
     * and `COURIER_REQUEST_FAILED` - with the courier's reason - if the
     * courier turns it down. In each case the order is left as it was.
     */
    public function store(StoreShipmentRequest $request, Order $order, ShipmentBooker $booker): JsonResponse
    {
        /** @var array{weight_kg?: float|int|string|null, cod_amount?: int|string|null, note?: string|null, city_id?: int|string|null, zone_id?: int|string|null, area_id?: int|string|null} $input */
        $input = $request->safe()->except('courier');

        $booker->book(
            $order,
            CourierName::from($request->string('courier')->toString()),
            $input,
            $this->authenticatedUser($request),
        );

        return (new OrderResource($this->loaded($order)))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Ask the courier now, instead of waiting for its webhook. Requires
     * `orders.fulfil`.
     */
    public function sync(Order $order, ShipmentTracker $tracker): OrderResource
    {
        $shipment = $order->shipment()->firstOrFail();

        $tracker->sync($shipment);

        return new OrderResource($this->loaded($order));
    }

    protected function loaded(Order $order): Order
    {
        return $order->refresh()->load(['items', 'history.user:id,name', 'payments', 'shipment.bookedBy:id,name']);
    }
}
