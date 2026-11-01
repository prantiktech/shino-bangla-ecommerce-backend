<?php

namespace App\Http\Resources\Api\V1\Shop;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of "my orders": enough to recognise the order and open it, without
 * loading every line of every order in the list.
 *
 * @mixin Order
 */
class OrderSummaryResource extends JsonResource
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
            'grand_total' => $this->grand_total,
            'amount_paid' => $this->amount_paid,
            'amount_due' => $this->amountDue(),
            'item_count' => $this->whenLoaded('items', fn (): int => (int) $this->items->sum('quantity')),
            'preview' => $this->whenLoaded('items', fn () => $this->items->take(3)->map(fn (OrderItem $item): array => [
                'name' => $item->product_name,
                'label' => $item->variant_label,
                'image' => $item->image_url,
                'quantity' => $item->quantity,
            ])->values()->all()),
            'can_cancel' => $this->status->isCustomerCancellable(),
            'placed_at' => $this->placed_at,
        ];
    }
}
