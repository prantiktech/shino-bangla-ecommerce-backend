<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the orders screen. Deliberately lean: the list is the busiest
 * page in the back office and must stay fast with a hundred thousand orders.
 *
 * @mixin Order
 */
class OrderListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            'source' => $this->source,
            'placed_by' => $this->whenLoaded('placedBy', fn (): ?array => $this->placedBy === null ? null : [
                'id' => $this->placedBy->id,
                'name' => $this->placedBy->name,
            ]),
            'handled_by' => $this->whenLoaded('handledBy', fn (): ?array => $this->handledBy === null ? null : [
                'id' => $this->handledBy->id,
                'name' => $this->handledBy->name,
                'at' => $this->handled_at,
            ]),
            'customer' => [
                'id' => $this->user_id,
                'is_guest' => $this->is_guest,
                'name' => $this->contact_name,
                'phone' => $this->contact_phone,
            ],
            'district' => $this->shipping_address['district'] ?? null,
            'item_count' => $this->whenCounted('items'),
            'grand_total' => $this->grand_total,
            'amount_paid' => $this->amount_paid,
            'amount_due' => $this->amountDue(),
            'shipment' => $this->whenLoaded('shipment', fn () => $this->shipment === null ? null : [
                'courier' => $this->shipment->courier,
                'courier_label' => $this->shipment->courier->label(),
                'consignment_id' => $this->shipment->consignment_id,
                'tracking_code' => $this->shipment->tracking_code,
                'state' => $this->shipment->state,
            ]),
            'placed_at' => $this->placed_at,
        ];
    }
}
