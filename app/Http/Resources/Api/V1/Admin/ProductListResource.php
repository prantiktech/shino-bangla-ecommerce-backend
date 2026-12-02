<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A row in the back office product list: enough to scan and pick, nothing
 * more. Open a product for its variants and descriptions.
 *
 * @mixin Product
 */
class ProductListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'status' => $this->status->value,
            'sku' => $this->whenLoaded('defaultVariant', fn () => $this->defaultVariant?->sku),
            'min_price' => $this->min_price,
            'max_price' => $this->max_price,
            'in_stock' => $this->in_stock,
            'stock_total' => $this->when(
                $this->resource->hasAttribute('variants_sum_stock'),
                fn (): int => (int) $this->resource->getAttribute('variants_sum_stock'),
            ),
            'variants_count' => $this->whenCounted('variants'),
            'is_featured' => $this->is_featured,
            'is_trending' => $this->is_trending,
            'is_new_arrival' => $this->is_new_arrival,
            'is_best_seller' => $this->is_best_seller,
            'brand' => $this->whenLoaded('brand', fn () => $this->brand === null ? null : ['id' => $this->brand->id, 'name' => $this->brand->name]),
            'category' => $this->whenLoaded('category', fn () => $this->category === null ? null : ['id' => $this->category->id, 'name' => $this->category->name]),
            'additional_categories_count' => $this->whenCounted('additionalCategories'),
            'image' => ImageResource::make($this->whenLoaded('mainImage')),
            'updated_at' => $this->updated_at?->toAtomString(),
        ];
    }
}
