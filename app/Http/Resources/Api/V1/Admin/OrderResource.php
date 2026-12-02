<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Services\Orders\OrderAddressService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order in the back office: everything the customer sees, plus what it
 * cost the shop, who has touched it, and where it may go next.
 *
 * `allowed_transitions` is the list the status screen offers; each entry names
 * the permission it needs, so the frontend can grey out what this member of
 * staff may not do. The API checks it again either way.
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
        // Every screen that returns an order shows who placed it, so it is
        // loaded here rather than by each of the controllers that build one.
        $this->resource->loadMissing(['placedBy:id,name', 'handledBy:id,name']);

        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'payment_method_label' => $this->payment_method->label(),
            'source' => $this->source,
            'placed_by' => $this->placedBy === null ? null : ['id' => $this->placedBy->id, 'name' => $this->placedBy->name],
            'handled_by' => $this->handledBy === null ? null : [
                'id' => $this->handledBy->id,
                'name' => $this->handledBy->name,
                'at' => $this->handled_at,
            ],

            'customer' => [
                'id' => $this->user_id,
                'is_guest' => $this->is_guest,
                'name' => $this->contact_name,
                'phone' => $this->contact_phone,
                'email' => $this->contact_email,
                'account_type' => $this->account_type,
                'group' => $this->customer_group_name,
            ],

            'shipping_address' => $this->shipping_address,
            'billing_address' => $this->billing_address ?? $this->shipping_address,
            'delivery' => [
                'zone_id' => $this->shipping_zone_id,
                'zone' => $this->shipping_zone_name,
                'days_min' => $this->delivery_days_min,
                'days_max' => $this->delivery_days_max,
                'weight_grams' => $this->weight_grams,
                // Whether changing the address leaves the delivery charge as
                // it is: booked with a courier, shipped or over, or paid for.
                'charge_locked' => app(OrderAddressService::class)->isChargeLocked($this->resource),
            ],

            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (OrderItem $item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'variant_id' => $item->product_variant_id,
                'name' => $item->product_name,
                'label' => $item->variant_label,
                'sku' => $item->sku,
                'image' => $item->image_url,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'unit_cost' => $item->unit_cost,
                'price_source' => $item->price_source,
                'discount' => $item->discount_amount,
                'vat_rate_bp' => $item->vat_rate_bp,
                'vat' => $item->vat_amount,
                'line_total' => $item->line_total,
            ])->all()),

            'totals' => [
                'subtotal' => $this->subtotal,
                'discount' => $this->discount_total,
                'vat' => $this->vat_total,
                'shipping' => $this->shipping_total,
                'shipping_vat' => $this->shipping_vat,
                'grand_total' => $this->grand_total,
                'amount_paid' => $this->amount_paid,
                'amount_due' => $this->amountDue(),
                'cost' => $this->whenLoaded('items', fn (): int => (int) $this->items->sum(
                    static fn (OrderItem $item): int => ($item->unit_cost ?? 0) * $item->quantity,
                )),
            ],
            'coupon_code' => $this->coupon_code,
            'currency' => $this->currency,
            'customer_note' => $this->customer_note,

            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn (Payment $payment): array => [
                'tran_id' => $payment->tran_id,
                'state' => $payment->state,
                'amount' => $payment->amount,
                'card_type' => $payment->card_type,
                'bank_tran_id' => $payment->bank_tran_id,
                'failure_reason' => $payment->failure_reason,
                // Money that arrived for an order nobody was waiting on any
                // more. Staff have to decide what to do with it.
                'needs_attention' => $payment->state->needsAttention(),
                'validated_at' => $payment->validated_at,
                'created_at' => $payment->created_at,
            ])->all()),

            'shipment' => $this->whenLoaded('shipment', fn () => $this->shipment === null ? null : new ShipmentResource($this->shipment)),

            'allowed_transitions' => array_map(static fn (OrderStatus $status): array => [
                'status' => $status,
                'permission' => $status->permission(),
            ], $this->resource->allowedNextStatuses()),

            'payment_expires_at' => $this->payment_expires_at,
            'stock_released_at' => $this->stock_released_at,
            // Where it came from: what this API saw, and what the frontend
            // reported as the shopper's own address. Either can be blocked.
            'ip_address' => $this->ip_address,
            'customer_ip' => $this->customer_ip,
            'placed_at' => $this->placed_at,
            'confirmed_at' => $this->confirmed_at,
            'delivered_at' => $this->delivered_at,
            'cancelled_at' => $this->cancelled_at,

            'history' => $this->whenLoaded('history', fn () => $this->history->map(fn (OrderStatusHistory $entry): array => [
                'from' => $entry->from_status,
                'to' => $entry->to_status,
                'note' => $entry->note,
                'by' => $entry->user?->name,
                'at' => $entry->created_at,
            ])->all()),
        ];
    }
}
