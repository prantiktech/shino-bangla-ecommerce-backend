<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Enums\ProductLinkType;
use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Product;
use App\Models\ProductOption;
use App\Models\ProductOptionValue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product as the back office edits it. The shape mirrors what the create
 * and edit endpoints accept, so the edit form can be filled straight from it
 * and sent back. Money in poisha.
 *
 * @mixin Product
 */
class ProductResource extends JsonResource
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
            'brand_id' => $this->brand_id,
            'category_id' => $this->category_id,
            'brand' => $this->whenLoaded('brand', fn () => $this->brand === null ? null : ['id' => $this->brand->id, 'name' => $this->brand->name]),
            'category' => $this->whenLoaded('category', fn () => $this->category === null ? null : ['id' => $this->category->id, 'name' => $this->category->name]),
            // "Also show in": more categories the product is listed under. VAT, the breadcrumb and reports follow `category`.
            'additional_category_ids' => $this->whenLoaded('additionalCategories', fn () => $this->additionalCategories->modelKeys()),
            'additional_categories' => $this->whenLoaded('additionalCategories', fn () => $this->additionalCategories
                ->map(static fn ($category): array => ['id' => $category->id, 'name' => $category->name])->values()->all()),
            'short_description' => $this->short_description,
            'description' => $this->description,
            'specifications' => $this->specifications ?? [],
            'video_url' => $this->video_url,
            'is_featured' => $this->is_featured,
            'is_trending' => $this->is_trending,
            'is_new_arrival' => $this->is_new_arrival,
            'is_best_seller' => $this->is_best_seller,
            // Own delivery charge per zone (heavy items), poisha. A zone not listed uses its normal rate.
            'shipping_charges' => $this->whenLoaded('shippingCharges', fn (): array => $this->shippingCharges
                ->map(static fn ($charge): array => ['zone_id' => $charge->shipping_zone_id, 'zone_name' => $charge->zone?->name, 'charge' => $charge->charge])
                ->values()->all()),
            'shipping_charge_per_piece' => $this->shipping_charge_per_piece,
            'seo_title' => $this->seo_title,
            'seo_description' => $this->seo_description,
            'seo_keywords' => $this->seo_keywords,
            'tags' => $this->whenLoaded('tags', fn () => $this->tags->pluck('name')->values()->all()),
            'option_type_id' => $this->whenLoaded('option', fn () => $this->option?->option_type_id),
            'option_name' => $this->whenLoaded('option', fn () => $this->option?->optionType?->name),
            // Every option, in order (up to 3). `option_type_id`/`option_name` above are the first one.
            'options' => $this->whenLoaded('options', fn (): array => $this->optionsList()),
            'variants' => ProductVariantResource::collection($this->whenLoaded('variants')),
            'main_image' => ImageResource::make($this->whenLoaded('mainImage')),
            'gallery' => ImageResource::collection($this->whenLoaded('gallery')),
            'links' => $this->whenLoaded('links', fn (): array => $this->groupLinks()),
            'min_price' => $this->min_price,
            'max_price' => $this->max_price,
            'in_stock' => $this->in_stock,
            'rating_avg' => (float) $this->rating_avg,
            'rating_count' => $this->rating_count,
            'sold_count' => $this->sold_count,
            'view_count' => $this->view_count,
            'published_at' => $this->published_at?->toAtomString(),
            'created_at' => $this->created_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
        ];
    }

    /**
     * @return array<string, list<array{id: int, name: string}>>
     */
    protected function groupLinks(): array
    {
        $groups = [];

        foreach (ProductLinkType::cases() as $type) {
            $groups[$type->value] = [];
        }

        foreach ($this->links as $linked) {
            /** @var \Illuminate\Database\Eloquent\Relations\Pivot $pivot */
            $pivot = $linked->getRelation('pivot');
            $groups[(string) $pivot->getAttribute('type')][] = ['id' => $linked->id, 'name' => $linked->name];
        }

        return $groups;
    }

    /**
     * @return list<array{option_type_id: int, name: string|null, values: list<array<string, mixed>>}>
     */
    protected function optionsList(): array
    {
        $options = [];

        foreach ($this->resource->options as $option) {
            /** @var ProductOption $option */
            $values = [];

            foreach ($option->values as $value) {
                /** @var ProductOptionValue $value */
                $image = $value->relationLoaded('image') ? $value->image : null;
                $values[] = [
                    'id' => $value->id,
                    'value' => $value->value,
                    'unit' => $value->unit,
                    'label' => $value->label(),
                    'image' => $image === null ? null : (new ImageResource($image))->resolve(),
                ];
            }

            $options[] = ['option_type_id' => $option->option_type_id, 'name' => $option->optionType?->name, 'values' => $values];
        }

        return $options;
    }
}
