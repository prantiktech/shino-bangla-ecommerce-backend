<?php

namespace App\Services\Cart;

use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Checkout\QuoteBuilder;

/**
 * The cart as the frontend shows it: its lines with current prices and
 * availability, what is saved for later, and the totals.
 *
 * Prices are read fresh every time. A line whose price has moved since it was
 * added is flagged rather than quietly recharged, and a line that has run out
 * or been taken off sale is marked unavailable so checkout can refuse it.
 */
class CartPresenter
{
    public function __construct(
        protected QuoteBuilder $quotes,
        protected CartService $carts,
    ) {}

    /**
     * @param  string|null  $token  handed back only when the cart was just created
     * @return array<string, mixed>
     */
    public function present(Cart $cart, ?User $customer, ?int $locationId = null, ?string $token = null): array
    {
        $items = $cart->items()->with(['variant.product.mainImage', 'variant.optionValues'])->get();

        $active = $items->reject(static fn (CartItem $item): bool => $item->saved_for_later)->values();
        $saved = $items->filter(static fn (CartItem $item): bool => $item->saved_for_later)->values();

        $onSale = $this->carts->visibleVariantIds(array_values(array_map(
            static fn (CartItem $item): int => $item->product_variant_id,
            $items->all(),
        )));

        $buyable = [];

        foreach ($active as $item) {
            if ($this->isAvailable($item, $onSale) && $item->variant !== null) {
                $buyable[] = ['variant' => $item->variant, 'quantity' => $item->quantity];
            }
        }

        $quote = $this->quotes->build($buyable, $customer, $cart->coupon_code, $locationId, $customer?->phone);

        /** @var array<int, array<string, mixed>> $lines */
        $lines = [];

        foreach ($quote['items'] as $line) {
            $lines[(int) $line['variant_id']] = $line;
        }

        return [
            'id' => $cart->id,
            'token' => $token,
            'items' => $active->map(fn (CartItem $item): array => $this->line($item, $lines[$item->product_variant_id] ?? null, $onSale))->values()->all(),
            'saved_for_later' => $saved->map(fn (CartItem $item): array => $this->line($item, null, $onSale))->values()->all(),
            'coupon' => $quote['coupon'],
            'coupon_error' => $quote['coupon_error'],
            'totals' => [
                'subtotal' => $quote['subtotal'],
                'discount' => $quote['discount_total'],
                'vat' => $quote['vat_total'],
                'shipping' => $quote['shipping_total'],
                'grand_total' => $quote['grand_total'],
            ],
            'shipping' => $quote['shipping'],
            'weight_grams' => $quote['weight_grams'],
            'item_count' => $active->sum('quantity'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $quoted  the priced line, absent when saved for later or unavailable
     * @param  list<int>  $onSale  variant ids still on sale
     * @return array<string, mixed>
     */
    protected function line(CartItem $item, ?array $quoted, array $onSale): array
    {
        $variant = $item->variant;
        $product = $variant?->product;
        $value = $variant?->optionValues->first();
        $available = $this->isAvailable($item, $onSale);

        return [
            'id' => $item->id,
            'variant_id' => $item->product_variant_id,
            'quantity' => $item->quantity,
            'saved_for_later' => $item->saved_for_later,
            'product' => $product === null ? null : [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'image' => $product->mainImage === null ? null : (new ImageResource($product->mainImage))->resolve(),
            ],
            'sku' => $variant?->sku,
            'label' => $value?->label(),
            'unit_price' => $quoted['unit_price'] ?? null,
            'compare_at' => $quoted['compare_at'] ?? null,
            'line_subtotal' => $quoted['line_subtotal'] ?? null,
            'discount' => $quoted['discount'] ?? null,
            'vat' => $quoted['vat'] ?? null,
            'line_total' => $quoted['line_total'] ?? null,
            'price_changed' => $quoted !== null && $quoted['unit_price'] !== $item->price_at_add,
            'price_when_added' => $item->price_at_add,
            'available' => $available,
            'stock' => $variant->stock ?? 0,
            'max_qty' => $variant?->max_order_qty,
            'min_qty' => $variant === null ? 1 : max(1, $variant->min_order_qty),
        ];
    }

    /**
     * Still on sale, and enough left for the quantity in the cart.
     *
     * @param  list<int>  $onSale
     */
    protected function isAvailable(CartItem $item, array $onSale): bool
    {
        $variant = $item->variant;

        if (! $variant instanceof ProductVariant || ! $variant->is_active) {
            return false;
        }

        return $variant->stock >= $item->quantity && in_array($variant->id, $onSale, true);
    }
}
