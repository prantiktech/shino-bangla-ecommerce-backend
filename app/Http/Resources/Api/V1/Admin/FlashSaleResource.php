<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\FlashSale;
use App\Models\FlashSaleItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A time-limited sale. Prices in poisha.
 *
 * @mixin FlashSale
 */
class FlashSaleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'starts_at' => $this->starts_at->toAtomString(),
            'ends_at' => $this->ends_at->toAtomString(),
            'is_active' => $this->is_active,
            'is_running' => $this->is_active && $this->starts_at->isPast() && $this->ends_at->isFuture(),
            'items_count' => $this->whenCounted('items'),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(static fn (FlashSaleItem $item): array => [
                'variant_id' => $item->product_variant_id,
                'sku' => $item->variant?->sku,
                'sale_price' => $item->sale_price,
                'usual_price' => $item->variant?->price,
            ])->values()->all()),
            'created_at' => $this->created_at?->toAtomString(),
        ];
    }
}
