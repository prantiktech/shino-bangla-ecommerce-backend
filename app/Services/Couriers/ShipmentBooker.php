<?php

namespace App\Services\Couriers;

use App\Enums\ActivityLogName;
use App\Enums\CourierName;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentState;
use App\Exceptions\InvalidOrderTransitionException;
use App\Exceptions\OrderNotShippableException;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Money\Money;
use App\Services\Orders\OrderStatusService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Sends a packed order to a courier and marks it shipped.
 *
 * The courier is asked first and the order moved after, never the other way:
 * an order marked shipped that no courier knows about is worse than a booked
 * parcel whose order still says packed. A lock per order stops a double click
 * booking two parcels; the order number, sent as the courier's invoice, stops
 * a retry after a timeout doing the same at the courier's end.
 */
class ShipmentBooker
{
    /** Used when the order does not know its own weight. */
    public const int DEFAULT_WEIGHT_GRAMS = 500;

    public function __construct(
        protected CourierManager $couriers,
        protected OrderStatusService $statuses,
        protected AuditLogger $audit,
    ) {}

    /**
     * @param  array{weight_kg?: float|int|string|null, cod_amount?: int|string|null, note?: string|null, city_id?: int|string|null, zone_id?: int|string|null, area_id?: int|string|null}  $input
     *
     * @throws OrderNotShippableException
     */
    public function book(Order $order, CourierName $courier, array $input, User $actor): Shipment
    {
        $lock = Cache::lock("orders:{$order->id}:shipment", 60);

        if (! $lock->get()) {
            throw new OrderNotShippableException('This order is being sent to a courier right now.');
        }

        try {
            $order->refresh();
            $this->ensureShippable($order);

            $client = $this->couriers->forBooking($courier);
            $parcel = new ParcelRequest(
                order: $order->loadMissing('items'),
                weightGrams: $this->weight($order, $input['weight_kg'] ?? null),
                codAmount: $this->cashToCollect($order, $input['cod_amount'] ?? null),
                note: isset($input['note']) && trim($input['note']) !== '' ? trim($input['note']) : null,
                area: $this->area($client, $courier, $input),
            );

            $booked = $client->book($parcel);

            $shipment = $this->record($order, $courier, $client->isSandbox(), $parcel, $booked, $actor);
        } finally {
            $lock->release();
        }

        try {
            $this->statuses->transition(
                $order,
                OrderStatus::Shipped,
                $actor,
                "Sent with {$courier->label()}, consignment {$booked->consignmentId}",
            );
        } catch (InvalidOrderTransitionException) {
            // Someone moved the order on while the courier was answering. The
            // parcel is booked and recorded; staff can set the status by hand.
        }

        return $shipment;
    }

    /**
     * Whether the order may go to a courier now: packed, and not already
     * booked. Public so the scan screen can ask before it asks staff for a
     * delivery area.
     *
     * @throws OrderNotShippableException
     */
    public function ensureShippable(Order $order): void
    {
        $booked = $order->shipment()->where('state', '!=', ShipmentState::Cancelled)->first();

        if ($booked !== null) {
            throw new OrderNotShippableException(
                "This order has already been sent with {$booked->courier->label()} (consignment {$booked->consignment_id}).",
            );
        }

        if ($order->status !== OrderStatus::Packed) {
            throw new OrderNotShippableException(
                "Only a packed order can be sent to a courier; this one is {$order->status->value}.",
            );
        }
    }

    protected function weight(Order $order, float|int|string|null $kilograms): int
    {
        if (is_numeric($kilograms) && (float) $kilograms > 0) {
            return (int) round(((float) $kilograms) * 1000);
        }

        return $order->weight_grams > 0 ? $order->weight_grams : self::DEFAULT_WEIGHT_GRAMS;
    }

    /**
     * What the rider should collect: as staff said, or else the whole order
     * unless it has been paid for already.
     */
    protected function cashToCollect(Order $order, int|string|null $amount): int
    {
        if (is_numeric($amount)) {
            return (int) $amount;
        }

        $paid = in_array($order->payment_status, [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded], true);

        return $paid ? 0 : $order->grand_total;
    }

    /**
     * The place picked from the courier's list. RedX wants its name as well as
     * its id, and the name is looked up here rather than taken from the
     * request, so a label cannot say one place while the id says another.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, int|string>
     *
     * @throws ValidationException
     */
    protected function area(CourierClient $client, CourierName $courier, array $input): array
    {
        $area = [];

        foreach ($courier->areaFields() as $field) {
            if (is_numeric($input[$field] ?? null)) {
                $area[$field] = (int) $input[$field];
            }
        }

        if ($courier !== CourierName::Redx || ! isset($area['area_id'])) {
            return $area;
        }

        foreach ($client->areas() as $known) {
            if (($known['id'] ?? null) === $area['area_id'] && is_string($known['name'] ?? null)) {
                return $area + ['area_name' => $known['name']];
            }
        }

        throw ValidationException::withMessages(['area_id' => ['RedX does not deliver to that area. Pick one from its list.']]);
    }

    protected function record(Order $order, CourierName $courier, bool $sandbox, ParcelRequest $parcel, BookedParcel $booked, User $actor): Shipment
    {
        $shipment = new Shipment;
        $shipment->forceFill([
            'order_id' => $order->id,
            'courier' => $courier,
            'is_sandbox' => $sandbox,
            'consignment_id' => $booked->consignmentId,
            'tracking_code' => $booked->trackingCode,
            'state' => ShipmentState::Booked,
            'courier_status' => $booked->status,
            'cod_amount' => $parcel->codAmount,
            'weight_grams' => $parcel->weightGrams,
            'delivery_charge' => $booked->deliveryCharge,
            'delivery_area' => $parcel->area === [] ? null : $parcel->area,
            'note' => $parcel->note,
            'payload' => $booked->payload,
            'user_id' => $actor->id,
            'synced_at' => now(),
        ])->save();

        $this->audit->record(
            ActivityLogName::Admin,
            'shipment_booked',
            "Order {$order->number}: sent with {$courier->label()}, consignment {$booked->consignmentId}",
            subject: $order,
            properties: [
                'courier' => $courier->value,
                'consignment_id' => $booked->consignmentId,
                'tracking_code' => $booked->trackingCode,
                'cod_amount' => $parcel->codAmount,
                'cod_amount_taka' => Money::toTaka($parcel->codAmount),
                'weight_grams' => $parcel->weightGrams,
                'is_sandbox' => $shipment->is_sandbox,
            ],
            causer: $actor,
        );

        return $shipment;
    }
}
