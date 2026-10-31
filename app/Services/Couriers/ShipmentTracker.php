<?php

namespace App\Services\Couriers;

use App\Enums\ActivityLogName;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentState;
use App\Exceptions\CourierRequestFailedException;
use App\Exceptions\CourierUnavailableException;
use App\Exceptions\InvalidOrderTransitionException;
use App\Models\CourierAccount;
use App\Models\Order;
use App\Models\Shipment;
use App\Services\Audit\AuditLogger;
use App\Services\Orders\OrderStatusService;
use Illuminate\Support\Facades\Log;

/**
 * Keeps a parcel's status in step with the courier's, and moves the order when
 * the parcel arrives or comes back.
 *
 * The courier's API is always asked directly. A webhook only says "look
 * again": none of the three couriers signs what it sends in a way that can be
 * checked - Pathao's webhook secret is the same for every merchant - so
 * nothing in a webhook's body is ever acted on.
 *
 * Delivered moves the order to Delivered and, for cash on delivery, marks it
 * paid: the rider has the money. Partly delivered moves it to Delivered but
 * leaves the payment for staff, since only part of the cash was collected.
 * Returned moves it to Returned, which puts the stock back. Anything staff
 * have already done by hand is left alone.
 */
class ShipmentTracker
{
    public function __construct(
        protected CourierManager $couriers,
        protected OrderStatusService $statuses,
        protected AuditLogger $audit,
    ) {}

    public function sync(Shipment $shipment): Shipment
    {
        if ($shipment->state->isFinished()) {
            return $shipment;
        }

        try {
            $status = $this->couriers->client(CourierAccount::for($shipment->courier))->status($shipment);
        } catch (CourierRequestFailedException|CourierUnavailableException $exception) {
            Log::info('Could not check a parcel with its courier', [
                'shipment_id' => $shipment->id,
                'courier' => $shipment->courier->value,
                'reason' => $exception->getMessage(),
            ]);

            // Still counts as asked, so the poller moves on to other parcels
            // instead of asking about this one first every time.
            $shipment->forceFill(['synced_at' => now()])->save();

            return $shipment;
        }

        $before = $shipment->state;

        $shipment->forceFill([
            'courier_status' => mb_substr($status->raw, 0, 64),
            'state' => $status->state,
            'delivery_charge' => $status->deliveryCharge ?? $shipment->delivery_charge,
            'synced_at' => now(),
            'finished_at' => $status->state->isFinished() ? now() : null,
        ])->save();

        if ($status->state !== $before) {
            $this->apply($shipment, $before);
        }

        return $shipment;
    }

    protected function apply(Shipment $shipment, ShipmentState $before): void
    {
        $order = $shipment->order()->firstOrFail();
        $courier = $shipment->courier->label();

        match ($shipment->state) {
            ShipmentState::Delivered => $this->delivered($order, $shipment, "Delivered by {$courier}", collected: true),
            ShipmentState::PartlyDelivered => $this->delivered($order, $shipment, "Partly delivered by {$courier}: check what came back and the cash collected", collected: false),
            ShipmentState::Returned => $this->move($order, OrderStatus::Returned, "Returned by {$courier}"),
            default => null,
        };

        $this->audit->record(
            ActivityLogName::System,
            'shipment_status',
            "Order {$order->number}: {$courier} parcel {$before->value} to {$shipment->state->value}",
            subject: $order,
            changes: ['old' => ['shipment_state' => $before->value], 'attributes' => ['shipment_state' => $shipment->state->value]],
            properties: [
                'courier' => $shipment->courier->value,
                'consignment_id' => $shipment->consignment_id,
                'courier_status' => $shipment->courier_status,
            ],
        );
    }

    protected function delivered(Order $order, Shipment $shipment, string $note, bool $collected): void
    {
        $this->move($order, OrderStatus::Delivered, $note);

        $order->refresh();

        if ($collected
            && $shipment->cod_amount > 0
            && $order->payment_method === PaymentMethod::CashOnDelivery
            && in_array($order->payment_status, [PaymentStatus::Unpaid, PaymentStatus::PartiallyPaid], true)) {
            $this->statuses->changePaymentStatus($order, PaymentStatus::Paid, null, "Cash collected by {$shipment->courier->label()}");
        }
    }

    protected function move(Order $order, OrderStatus $to, string $note): void
    {
        if ($order->status === $to) {
            return;
        }

        try {
            $this->statuses->transition($order, $to, null, $note);
        } catch (InvalidOrderTransitionException) {
            // Staff have already moved the order somewhere this cannot follow
            // - cancelled it, say. Their decision stands; the parcel's status
            // is still recorded for them to see.
        }
    }
}
