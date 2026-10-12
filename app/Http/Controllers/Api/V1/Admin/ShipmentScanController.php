<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CourierName;
use App\Enums\OrderStatus;
use App\Enums\ShipmentState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ScanReturnRequest;
use App\Http\Requests\Api\V1\Admin\ScanShipmentRequest;
use App\Http\Resources\Api\V1\Admin\OrderResource;
use App\Models\Order;
use App\Services\Couriers\CourierManager;
use App\Services\Couriers\ShipmentBooker;
use App\Services\Orders\OrderStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shipment screen's two scanners.
 *
 * A barcode scanner types what it reads and presses Enter, so each endpoint
 * takes the order number from the invoice barcode and acts at once, ready for
 * the next parcel. Every answer carries `result`, so the screen can show a
 * tick, a picker or an error without a second request.
 */
class ShipmentScanController extends Controller
{
    public function __construct(
        protected ShipmentBooker $booker,
        protected CourierManager $couriers,
        protected OrderStatusService $statuses,
    ) {}

    /**
     * Scan to shipping. Requires `orders.fulfil`.
     *
     * Only a **packed** order can be scanned. With a courier it is booked
     * exactly as the "ship with courier" button does; with none it is marked
     * shipped by hand. Pathao and RedX need a place from their own list that
     * a barcode cannot carry, so a scan for them without one answers 200
     * `result: needs_area` with the fields to ask for - send the same scan
     * again with them. A booking answers 201 `result: shipped` with the order.
     */
    public function shipping(ScanShipmentRequest $request): JsonResponse
    {
        $order = $this->find($request->string('number')->toString());
        $courier = CourierName::tryFrom($request->string('courier')->toString());
        $actor = $this->authenticatedUser($request);

        $this->booker->ensureShippable($order);

        if ($courier === null) {
            $this->statuses->transition($order, OrderStatus::Shipped, $actor, 'Shipped by hand (scanned)');

            return $this->shipped($order);
        }

        // Refused now rather than after staff have picked an area.
        $this->couriers->forBooking($courier);

        $missing = $this->missingAreaFields($courier, $request);

        if ($missing !== []) {
            return response()->json(['data' => [
                'result' => 'needs_area',
                'courier' => $courier,
                'area_fields' => $courier->areaFields(),
                'missing' => $missing,
                'order' => [
                    'id' => $order->id,
                    'number' => $order->number,
                    'contact_name' => $order->contact_name,
                    'contact_phone' => $order->contact_phone,
                    'shipping_address' => $order->shipping_address,
                    'grand_total' => $order->grand_total,
                ],
            ]]);
        }

        if ($request->filled('cod_amount') && $request->integer('cod_amount') > $order->grand_total) {
            throw ValidationException::withMessages(['cod_amount' => ['The cash to collect cannot be more than the order total.']]);
        }

        /** @var array{weight_kg?: float|int|string|null, cod_amount?: int|string|null, note?: string|null, city_id?: int|string|null, zone_id?: int|string|null, area_id?: int|string|null} $input */
        $input = $request->safe()->except(['number', 'courier']);

        $this->booker->book($order, $courier, $input, $actor);

        return $this->shipped($order);
    }

    /**
     * Scan to return. Requires `orders.refund`.
     *
     * A shipped or delivered order becomes Returned and its stock goes back
     * on the shelf. Its parcel is marked returned too, so the courier is not
     * asked about it any more.
     */
    public function returning(ScanReturnRequest $request): JsonResponse
    {
        $order = $this->find($request->string('number')->toString());

        $this->statuses->transition(
            $order,
            OrderStatus::Returned,
            $this->authenticatedUser($request),
            $request->filled('note') ? $request->string('note')->toString() : 'Returned (scanned)',
        );

        $shipment = $order->shipment()->first();

        if ($shipment !== null && ! $shipment->state->isFinished()) {
            $shipment->forceFill(['state' => ShipmentState::Returned, 'finished_at' => now()])->save();
        }

        return response()->json(['data' => [
            'result' => 'returned',
            'order' => (new OrderResource($this->loaded($order)))->resolve(),
        ]]);
    }

    /**
     * The order a scan names. Scanners sometimes add spaces or send the
     * letters in a different case; order numbers are upper case.
     *
     * @throws NotFoundHttpException
     */
    protected function find(string $number): Order
    {
        $number = strtoupper(trim($number));

        return Order::query()->where('number', $number)->first()
            ?? throw new NotFoundHttpException("No order has the number {$number}.");
    }

    /**
     * @return list<string>
     */
    protected function missingAreaFields(CourierName $courier, ScanShipmentRequest $request): array
    {
        $required = match ($courier) {
            CourierName::Pathao => ['city_id', 'zone_id'],
            CourierName::Redx => ['area_id'],
            CourierName::Steadfast => [],
        };

        return array_values(array_filter($required, static fn (string $field): bool => ! $request->filled($field)));
    }

    protected function shipped(Order $order): JsonResponse
    {
        return response()->json(['data' => [
            'result' => 'shipped',
            'order' => (new OrderResource($this->loaded($order)))->resolve(),
        ]], Response::HTTP_CREATED);
    }

    protected function loaded(Order $order): Order
    {
        return $order->refresh()->load(['items', 'history.user:id,name', 'payments', 'shipment.bookedBy:id,name']);
    }
}
