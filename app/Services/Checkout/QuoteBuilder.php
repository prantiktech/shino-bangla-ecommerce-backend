<?php

namespace App\Services\Checkout;

use App\Enums\SettingKey;
use App\Exceptions\ApiException;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Discounts\CouponValidator;
use App\Services\Money\Money;
use App\Services\Pricing\PricingService;
use App\Services\Settings\SettingsRepository;
use App\Services\Shipping\ShippingCalculator;
use App\Services\Tax\TaxService;

/**
 * Works out what an order comes to: the one place totals are calculated, used
 * by the cart, Buy Now and checkout alike, so the figure a shopper is shown is
 * the figure they are charged.
 *
 * The order of operations is what makes the arithmetic defensible:
 *
 * 1. each line is priced through the pricing service and multiplied out;
 * 2. a coupon's discount is worked out on the subtotal, then split across the
 *    lines in proportion to their value, with the odd poisha going to the
 *    largest remainders, so the parts add up to the discount exactly;
 * 3. VAT is charged per line on what is left after the discount, at that
 *    product's category rate - prices are entered without VAT;
 * 4. delivery is added, with VAT on it only if the store charges VAT on
 *    delivery.
 *
 * Money is in poisha throughout.
 */
class QuoteBuilder
{
    public function __construct(
        protected PricingService $pricing,
        protected TaxService $tax,
        protected CouponValidator $coupons,
        protected ShippingCalculator $shipping,
        protected SettingsRepository $settings,
    ) {}

    /**
     * @param  list<array{variant: ProductVariant, quantity: int}>  $lines
     * @param  bool  $strictCoupon  true at checkout, where a coupon that no longer applies must stop the order rather than be dropped quietly
     * @param  int|null  $shippingOverride  a delivery charge staff agreed with the customer, in place of the zone's rate (0 = free delivery)
     * @return array<string, mixed>
     *
     * @throws ApiException when `$strictCoupon` and the coupon cannot be used
     */
    public function build(
        array $lines,
        ?User $customer = null,
        ?string $couponCode = null,
        ?int $locationId = null,
        ?string $phone = null,
        bool $strictCoupon = false,
        bool $withShipping = true,
        ?int $shippingOverride = null,
    ): array {
        $quotes = $this->pricing->quoteMany($customer, array_column($lines, 'variant'));

        $items = [];
        $subtotal = 0;
        $weight = 0;
        $weights = [];

        foreach ($lines as $line) {
            $variant = $line['variant'];
            $quote = $quotes[$variant->id];
            $lineSubtotal = $quote->unitPrice * $line['quantity'];

            $items[] = [
                'variant_id' => $variant->id,
                'product_id' => $variant->product_id,
                'quantity' => $line['quantity'],
                'unit_price' => $quote->unitPrice,
                'compare_at' => $quote->compareAt,
                'price_source' => $quote->source,
                'line_subtotal' => $lineSubtotal,
                'vat_rate_bp' => $this->tax->rateForCategory($variant->product?->category_id),
            ];

            $subtotal += $lineSubtotal;
            $weights[] = ($variant->weight_grams ?? 0) * $line['quantity'];
            $weight += end($weights);
        }

        [$coupon, $discount, $couponError] = $this->coupon($couponCode, $subtotal, $customer, $phone, $strictCoupon);

        // Split the discount across the lines by value, exactly.
        $shares = Money::allocate($discount, array_column($items, 'line_subtotal'));
        $vatTotal = 0;

        foreach ($items as $index => $item) {
            $net = $item['line_subtotal'] - $shares[$index];
            $vat = $this->tax->vatOn($net, $item['vat_rate_bp']);

            $items[$index]['discount'] = $shares[$index];
            $items[$index]['net'] = $net;
            $items[$index]['vat'] = $vat;
            $items[$index]['line_total'] = $net + $vat;

            $vatTotal += $vat;
        }

        $shipping = $withShipping ? $this->shippingQuote($locationId, $this->shippingLines($items, $weights)) : null;

        if ($withShipping && $shippingOverride !== null) {
            $shipping = $this->overridden($shipping, $shippingOverride);
        }

        $shippingCharge = $shipping['charge'] ?? 0;
        $shippingVat = $shipping !== null ? $this->shippingVat($shippingCharge) : 0;

        return [
            'items' => $items,
            'subtotal' => $subtotal,
            'discount_total' => $discount,
            'coupon' => $coupon === null ? null : ['code' => $coupon, 'discount' => $discount],
            'coupon_error' => $couponError,
            'vat_total' => $vatTotal + $shippingVat,
            'shipping' => $shipping,
            'shipping_total' => $shippingCharge,
            'shipping_vat' => $shippingVat,
            'weight_grams' => $weight,
            'grand_total' => $subtotal - $discount + $vatTotal + $shippingCharge + $shippingVat,
        ];
    }

    /**
     * The VAT on a delivery charge: nothing unless the store charges VAT on
     * delivery, then the store's default rate.
     */
    public function shippingVat(int $charge): int
    {
        return $this->settings->boolean(SettingKey::VatOnShipping)
            ? $this->tax->vatOn($charge, $this->settings->integer(SettingKey::DefaultVatRate))
            : 0;
    }

    /**
     * @return array{0: string|null, 1: int, 2: string|null} code, discount, and why it was ignored
     *
     * @throws ApiException
     */
    protected function coupon(?string $code, int $subtotal, ?User $customer, ?string $phone, bool $strict): array
    {
        if ($code === null || trim($code) === '') {
            return [null, 0, null];
        }

        try {
            $coupon = $this->coupons->validate($code, $subtotal, $customer, $phone);
        } catch (ApiException $exception) {
            // In the cart a code that stopped applying - the order dropped
            // below its minimum - is set aside with a note, not an error page.
            if ($strict) {
                throw $exception;
            }

            return [null, 0, $exception->getMessage()];
        }

        return [$coupon->code, $this->coupons->discountFor($coupon, $subtotal), null];
    }

    /**
     * The zone's delivery details with the charge staff agreed instead of its
     * rate - products' own delivery charges included. Without a zone the
     * charge still applies, with no delivery days.
     *
     * @param  array<string, mixed>|null  $shipping
     * @return array<string, mixed>
     */
    protected function overridden(?array $shipping, int $charge): array
    {
        return [
            'zone_id' => null,
            'zone_name' => null,
            'delivery_days_min' => null,
            'delivery_days_max' => null,
            ...($shipping ?? []),
            'charge' => $charge,
            'free_applied' => false,
            'standard_charge' => $charge,
            'product_charges' => [],
            'overridden' => true,
        ];
    }

    /**
     * What the delivery charge is worked out from, one entry per line.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<int>  $weights
     * @return list<array{product_id: int, quantity: int, weight_grams: int, value: int}>
     */
    protected function shippingLines(array $items, array $weights): array
    {
        $lines = [];

        foreach ($items as $index => $item) {
            $lines[] = [
                'product_id' => (int) $item['product_id'],
                'quantity' => (int) $item['quantity'],
                'weight_grams' => $weights[$index],
                'value' => (int) $item['net'],
            ];
        }

        return $lines;
    }

    /**
     * @param  list<array{product_id: int, quantity: int, weight_grams: int, value: int}>  $lines
     * @return array<string, mixed>|null
     */
    protected function shippingQuote(?int $locationId, array $lines): ?array
    {
        $zone = $this->shipping->zoneFor($locationId);

        return $zone === null ? null : $this->shipping->quote($zone, $lines);
    }
}
