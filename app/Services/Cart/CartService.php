<?php

namespace App\Services\Cart;

use App\Enums\CartStatus;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\QuantityOutOfRangeException;
use App\Exceptions\VariantUnavailableException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalog\ProductCatalog;
use App\Services\Discounts\CouponValidator;
use App\Services\Pricing\PricingService;
use Illuminate\Support\Facades\DB;

/**
 * Everything that changes a cart.
 *
 * Nothing here reserves stock - that happens when the order is placed - but a
 * line is never accepted for more than is on the shelf, so a cart that looks
 * buyable usually is.
 */
class CartService
{
    public function __construct(
        protected ProductCatalog $catalog,
        protected PricingService $pricing,
        protected CouponValidator $coupons,
    ) {}

    /**
     * Add to a line, or start one. Quantities add up: adding 2 to a line of 3
     * makes 5, which is what a shopper expects from "add to cart" twice.
     *
     * @throws VariantUnavailableException|QuantityOutOfRangeException|InsufficientStockException
     */
    public function add(Cart $cart, int $variantId, int $quantity): CartItem
    {
        $variant = $this->purchasable($variantId);

        return DB::transaction(function () use ($cart, $variant, $quantity): CartItem {
            $item = $cart->items()->where('product_variant_id', $variant->id)->first();
            $total = ($item?->saved_for_later === false ? $item->quantity : 0) + $quantity;

            $this->assertQuantityAllowed($variant, $total);

            if ($item === null) {
                $item = $cart->items()->create([
                    'product_variant_id' => $variant->id,
                    'quantity' => $total,
                    'price_at_add' => $this->pricing->quote($cart->user, $variant)->unitPrice,
                ]);
            } else {
                $item->forceFill([
                    'quantity' => $total,
                    'saved_for_later' => false,
                    'price_at_add' => $this->pricing->quote($cart->user, $variant)->unitPrice,
                ])->save();
            }

            $cart->touchActivity();

            return $item;
        });
    }

    /**
     * @throws QuantityOutOfRangeException|InsufficientStockException|VariantUnavailableException
     */
    public function setQuantity(CartItem $item, int $quantity): CartItem
    {
        $variant = $this->purchasable($item->product_variant_id);
        $this->assertQuantityAllowed($variant, $quantity);

        $item->forceFill(['quantity' => $quantity])->save();
        $item->cart?->touchActivity();

        return $item;
    }

    public function remove(CartItem $item): void
    {
        $cart = $item->cart;
        $item->delete();
        $cart?->touchActivity();
    }

    /**
     * Move a line to "saved for later", or back into the cart. Saved lines
     * are kept but are not part of the total.
     */
    public function setSavedForLater(CartItem $item, bool $saved): CartItem
    {
        if (! $saved) {
            $this->assertQuantityAllowed($this->purchasable($item->product_variant_id), $item->quantity);
        }

        $item->forceFill(['saved_for_later' => $saved])->save();
        $item->cart?->touchActivity();

        return $item;
    }

    /**
     * Put a coupon on the cart, or take it off with null. The code is checked
     * now so the shopper hears about a problem at once, and again when the
     * order is placed.
     */
    public function setCoupon(Cart $cart, ?string $code, int $subtotal): void
    {
        if ($code !== null) {
            $this->coupons->validate($code, $subtotal, $cart->user, $cart->user?->phone);
        }

        $cart->forceFill(['coupon_code' => $code])->save();
    }

    /**
     * Fold a guest cart into the customer's own when they sign in.
     *
     * Quantities are added together and trimmed to what may be bought;
     * anything no longer for sale is dropped rather than blocking the merge.
     * Doing it twice is harmless: the guest cart is marked merged the first
     * time.
     */
    public function merge(Cart $guestCart, User $customer, Cart $target): Cart
    {
        return DB::transaction(function () use ($guestCart, $customer, $target): Cart {
            foreach ($guestCart->items()->get() as $item) {
                /** @var CartItem $item */
                $variant = ProductVariant::query()->find($item->product_variant_id);

                if ($variant === null) {
                    continue;
                }

                $existing = $target->items()->where('product_variant_id', $variant->id)->first();
                $wanted = $item->quantity + ($existing->quantity ?? 0);
                $quantity = $this->clampToAllowed($variant, $wanted);

                if ($quantity === 0) {
                    continue;
                }

                $existing === null
                    ? $target->items()->create([
                        'product_variant_id' => $variant->id,
                        'quantity' => $quantity,
                        'saved_for_later' => $item->saved_for_later,
                        'price_at_add' => $item->price_at_add,
                    ])
                    : $existing->forceFill([
                        'quantity' => $quantity,
                        'saved_for_later' => $existing->saved_for_later && $item->saved_for_later,
                    ])->save();
            }

            // The customer's own coupon wins; a guest's is only picked up when
            // they had none.
            if ($target->coupon_code === null && $guestCart->coupon_code !== null) {
                $target->forceFill(['coupon_code' => $guestCart->coupon_code])->save();
            }

            $guestCart->forceFill(['status' => CartStatus::Merged])->save();
            $target->forceFill(['user_id' => $customer->id, 'last_activity_at' => now()])->save();

            return $target;
        });
    }

    /**
     * Which of these variants are on sale, in one query - the cart checks
     * every line at once rather than one at a time.
     *
     * @param  list<int>  $variantIds
     * @return list<int>
     */
    public function visibleVariantIds(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        return array_values(ProductVariant::query()
            ->whereIn('id', $variantIds)
            ->where('is_active', true)
            ->whereIn('product_id', $this->catalog->visible()->select('id'))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all());
    }

    /**
     * The variant, if it can be bought at all.
     *
     * @throws VariantUnavailableException
     */
    public function purchasable(int $variantId): ProductVariant
    {
        $variant = ProductVariant::query()
            ->where('id', $variantId)
            ->where('is_active', true)
            ->whereIn('product_id', $this->catalog->visible()->select('id'))
            ->with('product:id,category_id,name,slug')
            ->first();

        return $variant ?? throw new VariantUnavailableException;
    }

    /**
     * Whether this many of a variant may be bought right now - used by Buy
     * Now, which has no cart line to have checked it already.
     *
     * @throws QuantityOutOfRangeException|InsufficientStockException
     */
    public function assertBuyable(ProductVariant $variant, int $quantity): void
    {
        $this->assertQuantityAllowed($variant, $quantity);
    }

    /**
     * @throws QuantityOutOfRangeException|InsufficientStockException
     */
    protected function assertQuantityAllowed(ProductVariant $variant, int $quantity): void
    {
        $minimum = max(1, $variant->min_order_qty);

        if ($quantity < $minimum || ($variant->max_order_qty !== null && $quantity > $variant->max_order_qty)) {
            throw new QuantityOutOfRangeException($minimum, $variant->max_order_qty);
        }

        if ($quantity > $variant->stock) {
            throw new InsufficientStockException([$variant->id => max(0, $variant->stock)]);
        }
    }

    /**
     * The largest quantity that would be accepted, or 0 when none would be.
     */
    protected function clampToAllowed(ProductVariant $variant, int $wanted): int
    {
        $quantity = min($wanted, $variant->stock, $variant->max_order_qty ?? $wanted);

        return $quantity >= max(1, $variant->min_order_qty) ? $quantity : 0;
    }
}
