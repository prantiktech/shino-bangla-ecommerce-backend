<?php

namespace App\Services\Checkout;

use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Payments\PaymentMethodRegistry;

/**
 * The checkout page's view of a quote: each line with the name and picture of
 * what is being bought, the totals, and the ways of paying on offer.
 *
 * It is the same {@see QuoteBuilder} figure the order will be written with, so
 * what the shopper approves is what they are charged.
 */
class QuotePresenter
{
    public function __construct(
        protected QuoteBuilder $quotes,
        protected PaymentMethodRegistry $methods,
    ) {}

    /**
     * @param  list<array{variant: ProductVariant, quantity: int}>  $lines
     * @param  int|null  $shippingOverride  a delivery charge staff agreed, in place of the zone's rate
     * @return array<string, mixed>
     */
    public function present(
        array $lines,
        ?User $customer,
        ?string $couponCode = null,
        ?int $districtId = null,
        ?string $phone = null,
        ?int $shippingOverride = null,
    ): array {
        $quote = $this->quotes->build(
            $lines,
            $customer,
            $couponCode,
            $districtId,
            $phone ?? $customer?->phone,
            shippingOverride: $shippingOverride,
        );

        $variants = [];

        foreach ($lines as $line) {
            $variants[$line['variant']->id] = $line['variant'];
        }

        $items = [];

        foreach ($quote['items'] as $item) {
            $variant = $variants[$item['variant_id']];
            $product = $variant->product;

            $items[] = [
                'variant_id' => $variant->id,
                'product_id' => $product?->id,
                'name' => $product->name ?? $variant->sku,
                'slug' => $product?->slug,
                'label' => $variant->relationLoaded('optionValues') ? $variant->optionLabel() : null,
                'sku' => $variant->sku,
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'compare_at' => $item['compare_at'],
                'discount' => $item['discount'],
                'vat_rate_bp' => $item['vat_rate_bp'],
                'vat' => $item['vat'],
                'line_total' => $item['line_total'],
            ];
        }

        return [
            'items' => $items,
            'coupon' => $quote['coupon'],
            'coupon_error' => $quote['coupon_error'],
            'shipping' => $quote['shipping'],
            'totals' => [
                'subtotal' => $quote['subtotal'],
                'discount' => $quote['discount_total'],
                'vat' => $quote['vat_total'],
                'shipping' => $quote['shipping_total'] + $quote['shipping_vat'],
                'grand_total' => $quote['grand_total'],
            ],
            'weight_grams' => $quote['weight_grams'],
            'payment_methods' => $this->methods->forCheckout(),
        ];
    }
}
