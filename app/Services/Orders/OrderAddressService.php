<?php

namespace App\Services\Orders;

use App\Enums\ActivityLogName;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Checkout\DraftBuilder;
use App\Services\Checkout\QuoteBuilder;
use App\Services\Money\Money;
use App\Services\Shipping\ShippingCalculator;
use Illuminate\Support\Facades\DB;

/**
 * Staff put right where an order goes, after the customer rings with a new
 * address - at any point in the order's life.
 *
 * Only the order's delivery details change: the receiver's name, mobile number
 * and address. The customer's own contact details, which fraud checks and
 * blocking go by, stay as they were placed.
 *
 * When the new district is in another delivery zone the delivery charge is
 * worked out again for that zone, from the order's own lines and prices -
 * nothing is repriced - and the delivery VAT and total follow. It is not
 * while the charge is locked ({@see self::isChargeLocked()}), or when staff
 * ask to keep the charge they agreed with the customer.
 */
class OrderAddressService
{
    /** Statuses at which the order is with the courier, or finished with. */
    protected const array LOCKED_STATUSES = [
        OrderStatus::Shipped,
        OrderStatus::Delivered,
        OrderStatus::Cancelled,
        OrderStatus::Returned,
        OrderStatus::Refunded,
    ];

    /** Payment statuses at which no money is settled against the total. */
    protected const array OPEN_PAYMENT_STATUSES = [
        PaymentStatus::Unpaid,
        PaymentStatus::Failed,
        PaymentStatus::PartiallyPaid,
    ];

    public function __construct(
        protected DraftBuilder $drafts,
        protected ShippingCalculator $shipping,
        protected QuoteBuilder $quotes,
        protected AuditLogger $audit,
    ) {}

    /**
     * Whether the delivery charge stays as it is whatever the address: once
     * the order is booked with a courier (who holds the amount to collect),
     * has shipped or is finished with, or once its payment is settled - paid,
     * at the gateway, or refunded.
     */
    public function isChargeLocked(Order $order): bool
    {
        $booked = $order->relationLoaded('shipment') ? $order->shipment !== null : $order->shipment()->exists();

        return $booked
            || in_array($order->status, self::LOCKED_STATUSES, true)
            || ! in_array($order->payment_status, self::OPEN_PAYMENT_STATUSES, true);
    }

    /**
     * Change the order's delivery name, mobile number and address.
     *
     * A partly paid order whose new total would come to no more than what has
     * already been paid keeps its charge: the customer would be owed money.
     *
     * @param  array<string, mixed>  $address  line1, line2, area, district_id, postcode
     */
    public function update(Order $order, string $name, string $phone, array $address, bool $keepCharge, User $actor): Order
    {
        $change = DB::transaction(function () use ($order, $name, $phone, $address, $keepCharge): ?array {
            // Locked so a payment or status change landing at the same moment
            // cannot be judged against the old total.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditable($locked);

            $shipping = $this->drafts->snapshot([...$address, 'name' => $name, 'phone' => $phone]);
            $districtId = is_int($shipping['district_id']) ? $shipping['district_id'] : null;
            $fill = ['shipping_address' => $shipping, 'district_id' => $districtId];

            // A billing address that was only ever the delivery address moves
            // with it; one the customer gave separately is theirs to change.
            if ($locked->billing_address !== null && $locked->billing_address == $locked->shipping_address) {
                $fill['billing_address'] = $shipping;
            }

            if ($districtId !== $locked->district_id) {
                $fill = [...$fill, ...$this->rezoned($locked, $districtId, $keepCharge)];
            }

            $locked->forceFill($fill);

            if (! $locked->isDirty()) {
                return null;
            }

            $locked->save();

            return ['before' => $before, 'after' => $this->auditable($locked)];
        });

        $order->refresh();

        if ($change !== null) {
            $this->audit->record(
                ActivityLogName::Admin,
                'order_address',
                "Order {$order->number}: delivery address changed".$this->chargeNote($change['before'], $change['after']),
                subject: $order,
                changes: $this->audit->diff($change['before'], $change['after']),
                causer: $actor,
            );
        }

        return $order;
    }

    /**
     * The zone the new district falls in and, when the zone is a different
     * one and the charge is not locked or kept, its delivery charge and the
     * totals that follow from it.
     *
     * @return array<string, mixed>
     */
    protected function rezoned(Order $order, ?int $districtId, bool $keepCharge): array
    {
        $zone = $this->shipping->zoneFor($districtId);

        if ($zone?->id === $order->shipping_zone_id) {
            return [];
        }

        $fill = [
            'shipping_zone_id' => $zone?->id,
            'shipping_zone_name' => $zone?->name,
            'delivery_days_min' => $zone?->delivery_days_min,
            'delivery_days_max' => $zone?->delivery_days_max,
        ];

        if ($keepCharge || $this->isChargeLocked($order)) {
            return $fill;
        }

        $charge = $zone === null ? 0 : $this->shipping->quote($zone, $this->shippingLines($order))['charge'];
        $vat = $this->quotes->shippingVat($charge);
        $grandTotal = $order->grand_total - $order->shipping_total - $order->shipping_vat + $charge + $vat;

        if ($order->payment_status === PaymentStatus::PartiallyPaid && $grandTotal <= $order->amount_paid) {
            return $fill;
        }

        return [
            ...$fill,
            'shipping_total' => $charge,
            'shipping_vat' => $vat,
            'vat_total' => $order->vat_total - $order->shipping_vat + $vat,
            'grand_total' => $grandTotal,
        ];
    }

    /**
     * The order's lines as the delivery charge is worked out from them, at the
     * prices it was placed at. Weight is each product's weight now: the order
     * keeps only its total.
     *
     * @return list<array{product_id: int, quantity: int, weight_grams: int, value: int}>
     */
    protected function shippingLines(Order $order): array
    {
        $items = $order->items()->get();
        $weights = ProductVariant::withTrashed()
            ->whereIn('id', $items->pluck('product_variant_id')->filter()->all())
            ->pluck('weight_grams', 'id');

        return array_values($items->map(static fn (OrderItem $item): array => [
            'product_id' => (int) $item->product_id,
            'quantity' => $item->quantity,
            'weight_grams' => (int) ($weights[$item->product_variant_id] ?? 0) * $item->quantity,
            'value' => $item->unit_price * $item->quantity - $item->discount_amount,
        ])->all());
    }

    /**
     * @return array<string, mixed>
     */
    protected function auditable(Order $order): array
    {
        return [
            'shipping_address' => $order->shipping_address,
            'billing_address' => $order->billing_address,
            'shipping_zone_name' => $order->shipping_zone_name,
            'shipping_total' => $order->shipping_total,
            'shipping_vat' => $order->shipping_vat,
            'grand_total' => $order->grand_total,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    protected function chargeNote(array $before, array $after): string
    {
        if ($before['shipping_total'] === $after['shipping_total']) {
            return '';
        }

        return ', delivery ৳'.Money::toTaka((int) $before['shipping_total']).' to ৳'.Money::toTaka((int) $after['shipping_total']);
    }
}
