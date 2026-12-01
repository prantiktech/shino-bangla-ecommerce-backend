<?php

namespace App\Services\Checkout;

use App\Enums\AccountType;
use App\Enums\CartStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SettingKey;
use App\Enums\StockMovementType;
use App\Events\OrderPlaced;
use App\Exceptions\EmptyCartException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\PaymentMethodUnavailableException;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Inventory\StockService;
use App\Services\Orders\OrderNumbers;
use App\Services\Payments\PaymentMethodRegistry;
use App\Services\Pricing\CustomerGroupResolver;
use App\Services\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;

/**
 * Turns a draft into an order.
 *
 * Everything happens in one transaction: prices are worked out afresh, stock
 * is reserved, the order and its lines are written with a full copy of what
 * was agreed, and the coupon is marked used. If any part fails - someone else
 * took the last one - nothing is left behind.
 *
 * Orders start Pending whatever the payment method. Cash and bank transfer
 * wait for staff to confirm them; an online payment confirms the order only
 * once the gateway has been asked and agrees it was paid.
 */
class PlaceOrder
{
    public function __construct(
        protected QuoteBuilder $quotes,
        protected StockService $stock,
        protected OrderNumbers $numbers,
        protected CustomerGroupResolver $groups,
        protected SettingsRepository $settings,
        protected PaymentMethodRegistry $methods,
    ) {}

    /**
     * @throws EmptyCartException|IdempotencyConflictException|PaymentMethodUnavailableException
     */
    public function place(OrderDraft $draft): Order
    {
        if ($draft->lines === []) {
            throw new EmptyCartException;
        }

        $this->methods->assertAvailable($draft->paymentMethod);

        if ($draft->idempotencyKey !== null) {
            $existing = Order::query()->where('idempotency_key', $draft->idempotencyKey)->first();

            if ($existing !== null) {
                // A retry of a request that already worked: the same order
                // comes back rather than a second one being placed.
                return $this->matches($existing, $draft) ? $existing : throw new IdempotencyConflictException;
            }
        }

        $order = DB::transaction(function () use ($draft): Order {
            $quote = $this->quotes->build(
                $draft->lines,
                $draft->customer,
                $draft->couponCode,
                $draft->districtId,
                $draft->contactPhone,
                strictCoupon: true,
                shippingOverride: $draft->shippingCharge,
            );

            $order = $this->write($draft, $quote);

            // Held from this moment, so the last one cannot be sold twice.
            $this->stock->apply(
                array_map(static fn (int $quantity): int => -$quantity, $this->quantities($draft)),
                StockMovementType::Sale,
                $order,
                "Order {$order->number}",
                $draft->customer,
            );

            $this->recordCouponUse($order, $draft);
            $draft->cart?->forceFill(['status' => CartStatus::Converted])->save();

            return $order;
        });

        OrderPlaced::dispatch($order);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    protected function write(OrderDraft $draft, array $quote): Order
    {
        $group = $this->groups->for($draft->customer);
        $online = $draft->paymentMethod->isOnline();

        $order = new Order;
        $order->forceFill([
            'number' => $this->numbers->next(),
            'user_id' => $draft->customer?->id,
            'placed_by' => $draft->placedBy?->id,
            'is_guest' => $draft->customer === null,
            'account_type' => $draft->customer->account_type ?? AccountType::Retail,
            'customer_group_id' => $group->id,
            'customer_group_name' => $group->name,
            'contact_name' => $draft->contactName,
            'contact_phone' => $draft->contactPhone,
            'contact_email' => $draft->contactEmail,
            'status' => OrderStatus::Pending,
            'payment_status' => $online ? PaymentStatus::Pending : PaymentStatus::Unpaid,
            'payment_method' => $draft->paymentMethod,
            'source' => $draft->source,
            'shipping_address' => $draft->shippingAddress,
            'district_id' => $draft->districtId,
            'billing_address' => $draft->billingAddress,
            'shipping_zone_id' => $quote['shipping']['zone_id'] ?? null,
            'shipping_zone_name' => $quote['shipping']['zone_name'] ?? null,
            'delivery_days_min' => $quote['shipping']['delivery_days_min'] ?? null,
            'delivery_days_max' => $quote['shipping']['delivery_days_max'] ?? null,
            'subtotal' => $quote['subtotal'],
            'discount_total' => $quote['discount_total'],
            'coupon_code' => $quote['coupon']['code'] ?? null,
            'vat_total' => $quote['vat_total'],
            'shipping_total' => $quote['shipping_total'],
            'shipping_vat' => $quote['shipping_vat'],
            'grand_total' => $quote['grand_total'],
            'amount_paid' => 0,
            'weight_grams' => $quote['weight_grams'],
            'customer_note' => $draft->note,
            'idempotency_key' => $draft->idempotencyKey,
            'payment_expires_at' => $online
                ? now()->addMinutes($this->settings->integer(SettingKey::OrderPaymentTimeout))
                : null,
            'placed_at' => now(),
            'ip_hash' => $draft->ipHash,
            'ip_address' => $draft->ipAddress,
            'customer_ip' => $draft->customerIp,
        ])->save();

        $variants = [];

        foreach ($draft->lines as $line) {
            $variants[$line['variant']->id] = $line['variant'];
        }

        foreach ($quote['items'] as $item) {
            $variant = $variants[$item['variant_id']];
            $product = $variant->product;
            // "Red / 6 mm": every option the variant is made of, copied onto the order.
            $label = $variant->relationLoaded('optionValues') ? $variant->optionLabel() : null;

            $order->items()->save(new OrderItem([
                'product_id' => $product?->id,
                'product_variant_id' => $variant->id,
                'product_name' => $product->name ?? $variant->sku,
                'variant_label' => $label,
                'sku' => $variant->sku,
                'image_url' => $product?->mainImage?->url,
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'compare_at' => $item['compare_at'],
                'unit_cost' => $variant->cost_price,
                'price_source' => $item['price_source'],
                'discount_amount' => $item['discount'],
                'vat_rate_bp' => $item['vat_rate_bp'],
                'vat_amount' => $item['vat'],
                'line_total' => $item['line_total'],
            ]));
        }

        $order->history()->create([
            'from_status' => null,
            'to_status' => OrderStatus::Pending,
            'note' => $draft->historyNote ?? 'Order placed',
            'user_id' => $draft->placedBy->id ?? $draft->customer?->id,
        ]);

        return $order->refresh();
    }

    /**
     * The coupon's use is recorded against both the account and the phone
     * number, so per-customer limits hold however the person checks out. The
     * row is locked while its counter goes up, so two orders placed at once
     * cannot both slip past the last use.
     */
    protected function recordCouponUse(Order $order, OrderDraft $draft): void
    {
        if ($order->coupon_code === null) {
            return;
        }

        $coupon = Coupon::query()->whereRaw('upper(code) = ?', [mb_strtoupper($order->coupon_code)])->lockForUpdate()->first();

        if ($coupon === null) {
            return;
        }

        CouponRedemption::query()->create([
            'coupon_id' => $coupon->id,
            'order_id' => $order->id,
            'user_id' => $draft->customer?->id,
            'phone' => $draft->contactPhone,
            'amount' => $order->discount_total,
        ]);

        $coupon->forceFill(['used_count' => $coupon->used_count + 1])->save();
    }

    /**
     * @return array<int, int> variant id => quantity
     */
    protected function quantities(OrderDraft $draft): array
    {
        $quantities = [];

        foreach ($draft->lines as $line) {
            $quantities[$line['variant']->id] = ($quantities[$line['variant']->id] ?? 0) + $line['quantity'];
        }

        return $quantities;
    }

    /**
     * Whether a repeated request is the same order as the one already placed,
     * rather than a different order sent with a stale key.
     */
    protected function matches(Order $order, OrderDraft $draft): bool
    {
        $wanted = $this->quantities($draft);
        $placed = $order->reservedStock();

        ksort($wanted);
        ksort($placed);

        return $wanted === $placed
            && $order->payment_method === $draft->paymentMethod
            && $order->contact_phone === $draft->contactPhone;
    }
}
