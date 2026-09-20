<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\PurchaseEntry;
use App\Models\PurchaseEntryItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A delivery from a supplier. Costs in poisha.
 *
 * @mixin PurchaseEntry
 */
class PurchaseEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference_no' => $this->reference_no,
            'supplier_name' => $this->supplier_name,
            'received_on' => $this->received_on->toDateString(),
            'note' => $this->note,
            'total_cost' => $this->total_cost,
            'items_count' => $this->whenCounted('items'),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(static fn (PurchaseEntryItem $item): array => [
                'variant_id' => $item->product_variant_id,
                'sku' => $item->variant?->sku,
                'product' => $item->variant?->product?->name,
                'quantity' => $item->quantity,
                'unit_cost' => $item->unit_cost,
            ])->all()),
            'recorded_by' => $this->whenLoaded('user', fn () => $this->user?->name),
            'created_at' => $this->created_at?->toAtomString(),
        ];
    }
}
