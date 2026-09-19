<?php

namespace App\Http\Resources\Api\V1\Catalog;

use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Product;
use App\Models\User;
use App\Services\Pricing\PricingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product as a card in a list: name, picture, price, rating, badges.
 * Everything else is on the product page.
 *
 * `price` is what the shopper pays, from the cheapest variant to the dearest
 * (equal for a product sold in one form), in poisha and without VAT.
 * `compare_at` is the undiscounted price of the cheapest variant, to show
 * struck through; `discount_percent` the biggest saving on offer.
 *
 * @mixin Product
 */
class ProductCardResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $customer = $user instanceof User ? $user : null;

        $range = $this->relationLoaded('variants')
            ? app(PricingService::class)->range($customer, $this->variants)
            : null;

        $discounts = $this->relationLoaded('variants')
            ? collect(app(PricingService::class)->quoteMany($customer, $this->variants))
                ->map(static fn ($quote): ?int => $quote->discountPercent())
                ->filter()
            : collect();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'image' => ImageResource::make($this->whenLoaded('mainImage')),
            'brand' => $this->whenLoaded('brand', fn () => $this->brand === null ? null : ['name' => $this->brand->name, 'slug' => $this->brand->slug]),
            'price' => $range === null ? null : [
                'min' => $range['min']->unitPrice,
                'max' => $range['max']->unitPrice,
                'compare_at' => $range['min']->compareAt,
                'discount_percent' => $discounts->isEmpty() ? null : $discounts->max(),
            ],
            'has_options' => $this->relationLoaded('variants') ? $this->variants->count() > 1 : null,
            'in_stock' => $this->in_stock,
            'rating' => ['average' => round((float) $this->rating_avg, 2), 'count' => $this->rating_count],
            'is_featured' => $this->is_featured,
            'is_trending' => $this->is_trending,
            'is_new_arrival' => $this->is_new_arrival,
            'is_best_seller' => $this->is_best_seller,
        ];
    }
}
