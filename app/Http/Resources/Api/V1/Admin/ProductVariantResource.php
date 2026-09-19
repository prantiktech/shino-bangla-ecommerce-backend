<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Http\Resources\Api\V1\ImageResource;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A variant as the back office edits it, cost price included. Money in
 * poisha.
 *
 * @mixin ProductVariant
 */
class ProductVariantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $value = $this->relationLoaded('optionValues') ? $this->optionValues->first() : null;

        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'is_default' => $this->is_default,
            'value' => $value?->value,
            'unit' => $value?->unit,
            'label' => $value?->label(),
            'price' => $this->price,
            'discount_price' => $this->discount_price,
            'cost_price' => $this->cost_price,
            'stock' => $this->stock,
            'low_stock_threshold' => $this->low_stock_threshold,
            'min_order_qty' => $this->min_order_qty,
            'max_order_qty' => $this->max_order_qty,
            'weight_grams' => $this->weight_grams,
            'is_active' => $this->is_active,
            'image' => ImageResource::make($this->whenLoaded('image')),
        ];
    }
}
