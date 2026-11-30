<?php

namespace App\Services\Checkout;

use App\Enums\CartStatus;
use App\Enums\OrderSource;
use App\Enums\PaymentMethod;
use App\Exceptions\EmptyCartException;
use App\Exceptions\VariantUnavailableException;
use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Cart\CartService;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Turns a checkout request into an {@see OrderDraft}.
 *
 * Cart checkout and Buy Now differ only in where the lines come from, so
 * everything else - who to contact, where it goes, which district the delivery
 * charge is worked out from - is decided in one place and behaves identically
 * either way.
 *
 * The address is copied, never referenced: `district_id` is kept so the order
 * can still be grouped by area, but the names are frozen as text.
 */
class DraftBuilder
{
    public function __construct(protected CartService $carts) {}

    /**
     * A draft for everything buyable in the cart.
     *
     * @param  array<string, mixed>  $data  validated checkout input
     *
     * @throws EmptyCartException|VariantUnavailableException
     */
    public function fromCart(Request $request, Cart $cart, ?User $customer, array $data): OrderDraft
    {
        return $this->draft($request, $customer, $data, $this->cartLines($cart), OrderSource::Cart, $cart->coupon_code, $cart);
    }

    /**
     * Everything in the cart that is not saved for later, as priceable lines.
     *
     * @return list<array{variant: ProductVariant, quantity: int}>
     *
     * @throws EmptyCartException|VariantUnavailableException
     */
    public function cartLines(Cart $cart): array
    {
        if ($cart->status !== CartStatus::Active) {
            throw new EmptyCartException;
        }

        $items = $cart->items()
            ->where('saved_for_later', false)
            ->with(['variant.product:id,category_id,name,slug', 'variant.optionValues'])
            ->get();

        return $this->lines($items->all());
    }

    /**
     * A draft for one item bought straight from a product page, with or
     * without an account.
     *
     * @param  array<string, mixed>  $data  validated Buy Now input
     *
     * @throws VariantUnavailableException
     */
    public function fromItem(Request $request, ?User $customer, array $data): OrderDraft
    {
        $lines = $this->itemLines((int) $data['variant_id'], (int) $data['quantity']);
        $coupon = is_string($data['coupon_code'] ?? null) ? $data['coupon_code'] : null;

        return $this->draft($request, $customer, $data, $lines, OrderSource::BuyNow, $coupon);
    }

    /**
     * One product page's worth of lines, checked the way the cart checks them:
     * on sale, in stock, and within the quantities the variant allows.
     *
     * @return list<array{variant: ProductVariant, quantity: int}>
     *
     * @throws VariantUnavailableException
     */
    public function itemLines(int $variantId, int $quantity): array
    {
        $variant = $this->carts->purchasable($variantId)->load('optionValues');
        $this->carts->assertBuyable($variant, $quantity);

        return [['variant' => $variant, 'quantity' => $quantity]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{variant: ProductVariant, quantity: int}>  $lines
     *
     * @throws EmptyCartException
     */
    protected function draft(
        Request $request,
        ?User $customer,
        array $data,
        array $lines,
        OrderSource $source,
        ?string $couponCode,
        ?Cart $cart = null,
    ): OrderDraft {
        if ($lines === []) {
            throw new EmptyCartException;
        }

        $shipping = $this->address($customer, $data, 'address')
            ?? throw new NotFoundHttpException('No delivery address was given.');

        $billing = $this->address($customer, $data, 'billing_address');

        return new OrderDraft(
            lines: $lines,
            customer: $customer,
            contactName: $this->contactName($customer, $data, $shipping),
            contactPhone: $this->contactPhone($customer, $data, $shipping),
            contactEmail: $this->contactEmail($customer, $data),
            shippingAddress: $shipping,
            billingAddress: $billing,
            districtId: is_numeric($shipping['district_id'] ?? null) ? (int) $shipping['district_id'] : null,
            paymentMethod: PaymentMethod::from((string) $data['payment_method']),
            source: $source,
            couponCode: $couponCode,
            note: is_string($data['note'] ?? null) && trim($data['note']) !== '' ? $data['note'] : null,
            idempotencyKey: $this->idempotencyKey($request),
            cart: $cart,
            ipHash: $this->ipHash($request),
            ipAddress: $request->ip(),
            customerIp: is_string($data['customer_ip'] ?? null) && $data['customer_ip'] !== '' ? $data['customer_ip'] : null,
        );
    }

    /**
     * Cart lines as priceable lines, minus anything that has gone off sale.
     *
     * @param  array<int, CartItem>  $items
     * @return list<array{variant: ProductVariant, quantity: int}>
     *
     * @throws VariantUnavailableException
     */
    protected function lines(array $items): array
    {
        $onSale = $this->carts->visibleVariantIds(array_values(array_map(
            static fn (CartItem $item): int => $item->product_variant_id,
            $items,
        )));

        $lines = [];

        foreach ($items as $item) {
            $variant = $item->variant;

            if ($variant === null || ! $variant->is_active || ! in_array($variant->id, $onSale, true)) {
                // Better to stop than to quietly sell them less than they
                // asked for and charge a total they never saw.
                throw new VariantUnavailableException;
            }

            $lines[] = ['variant' => $variant, 'quantity' => $item->quantity];
        }

        return $lines;
    }

    /**
     * The address to copy onto the order: one from the customer's address
     * book, or one typed into the checkout form.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    protected function address(?User $customer, array $data, string $key): ?array
    {
        $idKey = $key.'_id';

        if ($customer !== null && is_numeric($data[$idKey] ?? null)) {
            $address = $customer->addresses()->whereKey((int) $data[$idKey])->with(['division', 'district'])->first();

            if (! $address instanceof Address) {
                throw new NotFoundHttpException('That address is not in this account.');
            }

            return $address->snapshot() + ['district_id' => $address->district_id, 'division_id' => $address->division_id];
        }

        /** @var array<string, mixed>|null $typed */
        $typed = is_array($data[$key] ?? null) ? $data[$key] : null;

        return $typed === null ? null : $this->snapshot($typed);
    }

    /**
     * A typed address, with the division and district resolved to names so the
     * order reads on its own.
     *
     * @param  array<string, mixed>  $typed
     * @return array<string, mixed>
     */
    protected function snapshot(array $typed): array
    {
        $districtId = is_numeric($typed['district_id'] ?? null) ? (int) $typed['district_id'] : null;
        $district = $districtId === null ? null : Location::query()->with('parent')->find($districtId);

        return [
            'name' => $typed['name'] ?? null,
            'phone' => $typed['phone'] ?? null,
            'line1' => $typed['line1'] ?? null,
            'line2' => $typed['line2'] ?? null,
            'area' => $typed['area'] ?? null,
            'district' => $district?->name,
            'division' => $district?->parent?->name,
            'postcode' => $typed['postcode'] ?? null,
            'district_id' => $districtId,
            'division_id' => $district?->parent_id,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $shipping
     */
    protected function contactName(?User $customer, array $data, array $shipping): string
    {
        foreach ([$data['name'] ?? null, $shipping['name'] ?? null, $customer?->name] as $name) {
            if (is_string($name) && trim($name) !== '') {
                return $name;
            }
        }

        return 'Customer';
    }

    /**
     * The number the shop rings about this order. A guest must give one; it is
     * also what proves ownership when they later claim the order.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $shipping
     */
    protected function contactPhone(?User $customer, array $data, array $shipping): string
    {
        foreach ([$data['phone'] ?? null, $shipping['phone'] ?? null, $customer?->phone] as $phone) {
            if (is_string($phone) && trim($phone) !== '') {
                return $phone;
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function contactEmail(?User $customer, array $data): ?string
    {
        $email = $data['email'] ?? $customer?->email;

        return is_string($email) && trim($email) !== '' ? $email : null;
    }

    /**
     * The client's own key for this checkout, so a retried request cannot
     * place the order twice.
     */
    protected function idempotencyKey(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        return $key === '' ? null : mb_substr($key, 0, 64);
    }

    /**
     * The address is hashed, not stored: enough to spot a flood of guest
     * orders from one place, without keeping anyone's IP address.
     */
    protected function ipHash(Request $request): ?string
    {
        $ip = $request->ip();

        return $ip === null ? null : hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
