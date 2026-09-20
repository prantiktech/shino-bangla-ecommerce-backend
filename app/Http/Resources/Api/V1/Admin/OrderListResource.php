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
            'customer' => [
                'id' => $this->user_id,
                'is_guest' => $this->is_guest,
                'name' => $this->contact_name,
                'phone' => $this->contact_phone,
            ],
            'district' => $this->shipping_address['district'] ?? null,
            'item_count' => $this->whenCounted('items'),
            'grand_total' => $this->grand_total,
            'placed_at' => $this->placed_at,
        ];
    }
}
