<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A category. In the list, `depth` (0 for top level) and the order of the
 * list give the tree: each category follows its parent, and siblings appear
 * in their display order.
 *
 * @mixin Category
 */
class CategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'depth' => $this->when($this->resource->hasAttribute('depth'), fn () => (int) $this->resource->getAttribute('depth')),
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'vat_rate_bp' => $this->vat_rate_bp,
            'is_active' => $this->is_active,
            'seo_title' => $this->seo_title,
            'seo_description' => $this->seo_description,
            'seo_keywords' => $this->seo_keywords,
            'icon' => ImageResource::make($this->whenLoaded('icon')),
            'banner' => ImageResource::make($this->whenLoaded('banner')),
            'products_count' => $this->whenCounted('products'),
            // Products whose main category is elsewhere but which are also listed here.
            'linked_products_count' => $this->whenCounted('linkedProducts'),
            'created_at' => $this->created_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
        ];
    }
}
