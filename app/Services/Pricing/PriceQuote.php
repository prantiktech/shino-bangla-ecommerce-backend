<?php

namespace App\Services\Pricing;

/**
 * What one unit of a variant costs a particular shopper, and the limits on
 * how many they may buy. Money in poisha, VAT not included.
 */
final readonly class PriceQuote
{
    /**
     * @param  int  $unitPrice  what the shopper pays per unit
     * @param  int|null  $compareAt  the undiscounted price, to show struck through; null when there is no discount
     * @param  string  $source  where the price came from: `base`, `discount` (later also `flash_sale`, a group price)
     * @param  string  $priceGroup  the customer group the price was resolved for
     */
    public function __construct(
        public int $unitPrice,
        public ?int $compareAt,
        public string $source,
        public int $minQty,
        public ?int $maxQty,
        public string $priceGroup,
    ) {}

    /**
     * Percentage off, rounded down, for a "-15%" badge. Null without a discount.
     */
    public function discountPercent(): ?int
    {
        if ($this->compareAt === null || $this->compareAt <= 0) {
            return null;
        }

        return intdiv(($this->compareAt - $this->unitPrice) * 100, $this->compareAt);
    }
}
