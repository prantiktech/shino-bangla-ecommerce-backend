<?php

namespace App\Http\Resources\Api\V1\Shop;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order as the customer sees it: what they bought, what it cost, where it
 * is going and where it has got to.
 *
 * Every figure is the copy taken when the order was placed, not today's price.
 * Money is in poisha.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'payment_method_label' => $this->payment_method->label(),
            'source' => $this->source,

            'contact' => [
                'name' => $this->contact_name,
                'phone' => $this->contact_phone,
                'email' => $this->contact_email,
            ],
            'shipping_address' => $this->shipping_address,
            'billing_address' => $this->billing_address ?? $this->shipping_address,
            'delivery' => [
                'zone' => $this->shipping_zone_name,
                'days_min' => $this->delivery_days_min,
                'days_max' => $this->delivery_days_max,
            ],

            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (OrderItem $item): array => [
                'product_id' => $item->product_id,
                'variant_id' => $item->product_variant_id,
                'name' => $item->product_name,
                'label' => $item->variant_label,
                'sku' => $item->sku,
                'image' => $item->image_url,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'discount' => $item->discount_amount,
                'vat_rate_bp' => $item->vat_rate_bp,
                'vat' => $item->vat_amount,
                'line_total' => $item->line_total,
            ])->all()),

            'totals' => [
                'subtotal' => $this->subtotal,
                'discount' => $this->discount_total,
                'vat' => $this->vat_total,
                'shipping' => $this->shipping_total + $this->shipping_vat,
                'grand_total' => $this->grand_total,
                'amount_paid' => $this->amount_paid,
                'amount_due' => $this->amountDue(),
            ],
            'coupon_code' => $this->coupon_code,
            'currency' => $this->currency,
            'note' => $this->customer_note,

            // Where to follow the parcel, once it is with a courier.
            'tracking' => $this->whenLoaded('shipment', fn () => $this->shipment === null ? null : [
                'courier' => $this->shipment->courier->label(),
                'tracking_code' => $this->shipment->tracking_code ?? $this->shipment->consignment_id,
                'tracking_url' => $this->shipment->trackingUrl(),
            ]),

            'can_cancel' => $this->status->isCustomerCancellable(),
            'payment_expires_at' => $this->payment_expires_at,
            'placed_at' => $this->placed_at,
            'confirmed_at' => $this->confirmed_at,
            'delivered_at' => $this->delivered_at,
            'cancelled_at' => $this->cancelled_at,

            'timeline' => $this->whenLoaded('history', fn () => $this->history->map(fn (OrderStatusHistory $entry): array => [
                'status' => $entry->to_status,
                'note' => $entry->note,
                'at' => $entry->created_at,
            ])->all()),
        ];
    }
}
