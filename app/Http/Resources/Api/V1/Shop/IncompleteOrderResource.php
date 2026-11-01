<?php

namespace App\Http\Resources\Api\V1\Shop;

use App\Models\IncompleteOrder;
use App\Models\IncompleteOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the shop kept of an unfinished cart or Buy Now form, as the customer's
 * own frontend sees it: the products and when. Nothing staff wrote about it.
 *
 * @mixin IncompleteOrder
 */
class IncompleteOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(static fn (IncompleteOrderItem $item): array => [
                'variant_id' => $item->product_variant_id,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
            ])->all()),
            'subtotal' => $this->whenLoaded('items', fn (): int => $this->subtotal()),
            'last_activity_at' => $this->last_activity_at,
        ];
    }
}
