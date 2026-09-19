<?php

namespace App\Services\Catalog;

use App\Models\Product;

/**
 * Recomputes a product's price range and stock flag from its variants.
 *
 * These are copies kept on the product so the storefront can filter and sort
 * by price and availability with an index, instead of aggregating variants
 * for every product on every page. Call after any change to a product's
 * variants.
 */
class ProductSummaryRefresher
{
    public function __construct(protected SearchTextBuilder $searchText) {}

    public function refresh(Product $product): void
    {
        $variants = $product->variants()
            ->where('is_active', true)
            ->get(['id', 'price', 'discount_price', 'stock']);

        // The retail price range: what a shopper pays, discount included.
        $prices = $variants->map(static fn ($variant): int => $variant->discount_price ?? $variant->price);

        $product->forceFill([
            'min_price' => (int) ($prices->min() ?? 0),
            'max_price' => (int) ($prices->max() ?? 0),
            'in_stock' => $variants->contains(static fn ($variant): bool => $variant->stock > 0),
            'search_text' => $this->searchText->build($product),
        ])->save();
    }
}
