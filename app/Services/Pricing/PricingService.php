<?php

namespace App\Services\Pricing;

use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The one place that decides what a shopper pays.
 *
 * Nothing shown to a shopper reads a variant's price columns directly; it
 * asks here. Today the answer is the variant's own price, or its discount
 * price when one is set. Flash sales, and later prices per customer group
 * and quantity breaks for business accounts, are added here without touching
 * the cart, checkout, invoices or reports that depend on the answer.
 */
class PricingService
{
    public function __construct(
        protected CustomerGroupResolver $groups,
        protected FlashSaleIndex $flashSales,
    ) {}

    public function quote(?User $customer, ProductVariant $variant, int $quantity = 1): PriceQuote
    {
        return $this->resolve($variant, $this->groups->for($customer)->slug, $this->flashSales->activePrices());
    }

    /**
     * Quotes for many variants at once, keyed by variant id - one group lookup
     * for the whole list rather than one per variant.
     *
     * @param  iterable<ProductVariant>  $variants
     * @return array<int, PriceQuote>
     */
    public function quoteMany(?User $customer, iterable $variants): array
    {
        $group = $this->groups->for($customer)->slug;
        $flashPrices = $this->flashSales->activePrices();
        $quotes = [];

        foreach ($variants as $variant) {
            $quotes[$variant->id] = $this->resolve($variant, $group, $flashPrices);
        }

        return $quotes;
    }

    /**
     * The lowest and highest quote among the variants, for a "from ৳350"
     * price on a product card.
     *
     * @param  Collection<int, ProductVariant>  $variants
     * @return array{min: PriceQuote, max: PriceQuote}|null
     */
    public function range(?User $customer, Collection $variants): ?array
    {
        $quotes = collect($this->quoteMany($customer, $variants))->sortBy(static fn (PriceQuote $quote): int => $quote->unitPrice);

        $min = $quotes->first();
        $max = $quotes->last();

        return $min === null || $max === null ? null : ['min' => $min, 'max' => $max];
    }

    /**
     * @param  array<int, int>  $flashPrices
     */
    protected function resolve(ProductVariant $variant, string $group, array $flashPrices): PriceQuote
    {
        $discounted = $variant->discount_price !== null && $variant->discount_price < $variant->price;
        $price = $discounted ? (int) $variant->discount_price : $variant->price;
        $source = $discounted ? 'discount' : 'base';

        // A flash sale wins only while it actually undercuts the shelf price.
        $flash = $flashPrices[$variant->id] ?? null;

        if ($flash !== null && $flash < $price) {
            $price = $flash;
            $source = 'flash_sale';
            $discounted = true;
        }

        return new PriceQuote(
            unitPrice: $price,
            compareAt: $discounted ? $variant->price : null,
            source: $source,
            minQty: max(1, $variant->min_order_qty),
            maxQty: $variant->max_order_qty,
            priceGroup: $group,
        );
    }
}
