<?php

namespace Tests\Feature\Shop;

use App\Enums\CartStatus;
use App\Enums\ContactChannel;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PermissionName;
use App\Enums\SettingKey;
use App\Events\ContactVerified;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\User;
use App\Notifications\NewOrderAlert;
use App\Notifications\OrderPlacedNotification;
use App\Services\Orders\OrderStatusService;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * Placing orders: from the cart with an account, and through Buy Now without
 * one.
 */
class CheckoutTest extends ApiTestCase
{
    protected Location $district;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->seed(BangladeshLocationSeeder::class);

        $this->district = Location::query()->where('level', 'district')->where('name', 'Dhaka')->sole();

        $zone = ShippingZone::query()->create([
            'name' => 'Inside Dhaka',
            'type' => 'inside_city',
            'rate_basis' => 'flat',
            'is_default' => true,
            'delivery_days_min' => 1,
            'delivery_days_max' => 2,
        ]);
        $zone->rates()->create(['range_from' => 0, 'charge' => 6_000]);
    }

    protected function variant(int $price = 100_000, int $stock = 10, ?int $vatRate = 1500): ProductVariant
    {
        $category = Category::factory()->create(['vat_rate_bp' => $vatRate]);
        $variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => $price, 'stock' => $stock])->save();

        return $variant;
    }

    /**
     * @return array<string, mixed>
     */
    protected function address(): array
    {
        return [
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'line1' => 'House 12, Road 4',
            'area' => 'Dhanmondi',
            'district_id' => $this->district->id,
        ];
    }

    protected function customerWithCart(ProductVariant $variant, int $quantity = 2, string $phone = '+8801712345678'): User
    {
        $customer = User::factory()->customer()->withPhone($phone)->create();

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => $quantity])
            ->assertCreated();

        return $customer;
    }

    public function test_a_cash_order_is_placed_pending_and_holds_its_stock(): void
    {
        $variant = $this->variant(100_000, stock: 10);
        $customer = $this->customerWithCart($variant);
        $token = $this->tokenFor($customer);

        $response = $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.checkout.store'), [
                'address' => $this->address(),
                'payment_method' => 'cod',
                'note' => 'Please call before delivery',
            ])
            ->assertCreated()
            // Cash orders always wait for staff to confirm them, whoever placed
            // them - that is the shop's rule, not a default.
            ->assertJsonPath('data.status', OrderStatus::Pending->value)
            ->assertJsonPath('data.payment_status', PaymentStatus::Unpaid->value)
            ->assertJsonPath('data.totals.subtotal', 200_000)
            ->assertJsonPath('data.totals.vat', 30_000)
            ->assertJsonPath('data.totals.shipping', 6_000)
            ->assertJsonPath('data.totals.grand_total', 236_000);

        $number = $response->json('data.number');
        $order = Order::query()->where('number', $number)->sole();

        $this->assertSame(8, $variant->refresh()->stock, 'Placing the order must hold the stock at once.');
        $this->assertSame($customer->id, $order->user_id);
        $this->assertFalse($order->is_guest);
        $this->assertSame(CartStatus::Converted, Cart::query()->where('user_id', $customer->id)->sole()->status);
        $this->assertSame('Order placed', $order->history()->sole()->note);
    }

    public function test_the_same_idempotency_key_returns_the_first_order_rather_than_placing_a_second(): void
    {
        $variant = $this->variant(100_000, stock: 10);
        $customer = $this->customerWithCart($variant, quantity: 1);
        $token = $this->tokenFor($customer);

        $payload = ['address' => $this->address(), 'payment_method' => 'cod'];
        $headers = ['Idempotency-Key' => 'checkout-abc-123'];

        $first = $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.checkout.store'), $payload, $headers)
            ->assertCreated()
            ->json('data.number');

        $second = $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.checkout.store'), $payload, $headers)
            ->assertCreated()
            ->json('data.number');

        $this->assertSame($first, $second);
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(9, $variant->refresh()->stock, 'The retry must not reserve the stock twice.');

        // The same key on a different order is the client's mistake, not a
        // retry, and is said so rather than answered with the earlier order.
        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.checkout.store'), [...$payload, 'payment_method' => 'bank_transfer'], $headers)
            ->assertStatus(409)
            ->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
    }

    public function test_an_order_for_more_than_is_left_is_refused_and_leaves_nothing_behind(): void
    {
        $variant = $this->variant(100_000, stock: 5);
        $customer = $this->customerWithCart($variant, quantity: 5);

        // Someone else buys four of them while this customer is checking out.
        $variant->forceFill(['stock' => 1])->save();

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        $this->assertSame(0, Order::query()->count(), 'A failed checkout must not leave a half-written order.');
        $this->assertSame(1, $variant->refresh()->stock);
        $this->assertSame(CartStatus::Active, Cart::query()->where('user_id', $customer->id)->sole()->status);
    }

    public function test_a_payment_method_the_shop_has_switched_off_is_refused(): void
    {
        app(SettingsRepository::class)->update([SettingKey::BankTransferEnabled->value => false]);

        $customer = $this->customerWithCart($this->variant());

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'bank_transfer'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'PAYMENT_METHOD_UNAVAILABLE');
    }

    public function test_the_quote_shows_the_same_total_the_order_is_written_with(): void
    {
        $variant = $this->variant(100_000, stock: 10);
        $customer = $this->customerWithCart($variant);
        $token = $this->tokenFor($customer);

        $quoted = $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.checkout.quote'), ['district_id' => $this->district->id])
            ->assertOk()
            ->assertJsonPath('data.payment_methods.0.method', 'cod')
            ->json('data.totals.grand_total');

        $placed = $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated()
            ->json('data.totals.grand_total');

        $this->assertSame($quoted, $placed);
    }

    public function test_a_visitor_can_buy_now_without_an_account(): void
    {
        $variant = $this->variant(100_000, stock: 4);

        $number = $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => $this->address(),
            'payment_method' => 'cod',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', OrderStatus::Pending->value)
            ->assertJsonPath('data.source', 'buy_now')
            ->json('data.number');

        $order = Order::query()->where('number', $number)->sole();

        $this->assertTrue($order->is_guest);
        $this->assertNull($order->user_id);
        $this->assertSame('+8801712345678', $order->contact_phone, 'The number is stored the way an account stores one.');
        $this->assertSame(3, $variant->refresh()->stock);
    }

    public function test_buy_now_needs_a_mobile_number(): void
    {
        $variant = $this->variant();

        $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => 'rafi@example.com',
            'address' => $this->address(),
            'payment_method' => 'cod',
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
    }

    public function test_a_guest_order_is_tracked_by_its_number_and_phone_and_nothing_else(): void
    {
        $variant = $this->variant();

        $number = $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => $this->address(),
            'payment_method' => 'cod',
        ])->assertCreated()->json('data.number');

        $this->getJson(route('api.v1.orders.track', ['number' => $number, 'phone' => '01712345678']))
            ->assertOk()
            ->assertJsonPath('data.number', $number);

        // A wrong number answers exactly as an unknown order does, so the
        // endpoint cannot be used to find out who shops here.
        $this->getJson(route('api.v1.orders.track', ['number' => $number, 'phone' => '01812345678']))
            ->assertNotFound();

        $this->getJson(route('api.v1.orders.track', ['number' => '260101-AAAAA', 'phone' => '01712345678']))
            ->assertNotFound();
    }

    public function test_a_guest_order_joins_the_account_that_proves_the_number_is_theirs(): void
    {
        $variant = $this->variant();

        $number = $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => $this->address(),
            'payment_method' => 'cod',
        ])->assertCreated()->json('data.number');

        $customer = User::factory()->customer()->withPhone('+8801712345678')->create();
        ContactVerified::dispatch($customer, ContactChannel::Phone);

        $this->assertSame($customer->id, Order::query()->where('number', $number)->value('user_id'));

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->getJson(route('api.v1.me.orders.show', $number))
            ->assertOk()
            ->assertJsonPath('data.number', $number);
    }

    public function test_a_customer_sees_their_own_orders_and_no_one_elses(): void
    {
        $variant = $this->variant(100_000, stock: 20);
        $mine = $this->customerWithCart($variant, quantity: 1);

        $this->asFreshRequest()->withToken($this->tokenFor($mine))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated();

        $theirs = $this->customerWithCart($variant, quantity: 1, phone: '+8801812345678');
        $number = $this->asFreshRequest()->withToken($this->tokenFor($theirs))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated()
            ->json('data.number');

        $this->asFreshRequest()->withToken($this->tokenFor($mine))
            ->getJson(route('api.v1.me.orders.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->asFreshRequest()->withToken($this->tokenFor($mine))
            ->getJson(route('api.v1.me.orders.show', $number))
            ->assertNotFound();
    }

    public function test_a_customer_sees_what_is_paid_and_due_in_their_order_list(): void
    {
        $variant = $this->variant(100_000, stock: 20);
        $customer = $this->customerWithCart($variant, quantity: 1);

        $number = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated()
            ->assertJsonPath('data.totals.amount_paid', 0)
            ->json('data.number');

        $order = Order::query()->where('number', $number)->sole();
        app(OrderStatusService::class)->markPartiallyPaid($order, 30_000);

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->getJson(route('api.v1.me.orders.index'))
            ->assertOk()
            ->assertJsonPath('data.0.payment_status', 'partially_paid')
            ->assertJsonPath('data.0.amount_paid', 30_000)
            ->assertJsonPath('data.0.amount_due', $order->grand_total - 30_000);
    }

    public function test_a_customer_may_cancel_only_while_the_shop_has_not_started(): void
    {
        $variant = $this->variant(100_000, stock: 10);
        $customer = $this->customerWithCart($variant, quantity: 2);

        $number = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated()
            ->json('data.number');

        $this->assertSame(8, $variant->refresh()->stock);

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.orders.cancel', $number), ['reason' => 'Ordered the wrong size'])
            ->assertOk()
            ->assertJsonPath('data.status', OrderStatus::Cancelled->value);

        $this->assertSame(10, $variant->refresh()->stock, 'Cancelling puts the stock back.');

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.orders.cancel', $number))
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');

        $this->assertSame(10, $variant->refresh()->stock, 'And puts it back exactly once.');
    }

    public function test_an_order_keeps_the_prices_it_was_placed_at(): void
    {
        $variant = $this->variant(100_000, stock: 10);
        $customer = $this->customerWithCart($variant, quantity: 1);

        $number = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated()
            ->json('data.number');

        // The shop puts its prices up and changes the VAT rate afterwards.
        $variant->forceFill(['price' => 250_000])->save();
        $variant->product?->category?->forceFill(['vat_rate_bp' => 500])->save();

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->getJson(route('api.v1.me.orders.show', $number))
            ->assertOk()
            ->assertJsonPath('data.items.0.unit_price', 100_000)
            ->assertJsonPath('data.items.0.vat_rate_bp', 1500)
            ->assertJsonPath('data.totals.grand_total', 121_000);
    }

    public function test_a_coupon_is_counted_against_the_order_that_used_it(): void
    {
        Coupon::query()->create(['code' => 'EID10', 'type' => 'percent', 'value' => 1000]);

        $variant = $this->variant(100_000, stock: 10);
        $customer = $this->customerWithCart($variant, quantity: 1);
        $token = $this->tokenFor($customer);

        $this->asFreshRequest()->withToken($token)
            ->putJson(route('api.v1.cart.coupon.apply'), ['code' => 'EID10'])
            ->assertOk();

        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated()
            ->assertJsonPath('data.coupon_code', 'EID10')
            ->assertJsonPath('data.totals.discount', 10_000);

        $this->assertSame(1, Coupon::query()->where('code', 'EID10')->value('used_count'));
        $this->assertDatabaseHas('coupon_redemptions', ['user_id' => $customer->id, 'amount' => 10_000]);
    }

    public function test_the_invoice_is_a_pdf_the_owner_can_download(): void
    {
        $variant = $this->variant(100_000, stock: 10);
        $customer = $this->customerWithCart($variant, quantity: 1);

        $number = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated()
            ->json('data.number');

        $response = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->get(route('api.v1.me.orders.invoice', $number))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());

        $stranger = User::factory()->customer()->create();

        $this->asFreshRequest()->withToken($this->tokenFor($stranger))
            ->get(route('api.v1.me.orders.invoice', $number))
            ->assertNotFound();
    }

    public function test_the_customer_and_the_shop_are_both_told_about_a_new_order(): void
    {
        app(SettingsRepository::class)->update([SettingKey::OrderConfirmationSms->value => true]);

        $manager = User::factory()->withPermissions(PermissionName::OrdersView)->create();
        $variant = $this->variant(100_000, stock: 10);
        $customer = $this->customerWithCart($variant, quantity: 1);

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated();

        Notification::assertSentTo($customer, OrderPlacedNotification::class);
        Notification::assertSentTo($manager, NewOrderAlert::class);
    }

    public function test_a_guest_is_told_on_the_number_they_gave(): void
    {
        app(SettingsRepository::class)->update([SettingKey::OrderConfirmationSms->value => true]);
        $variant = $this->variant();

        $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => $this->address(),
            'payment_method' => 'cod',
        ])->assertCreated();

        // Nobody to notify by account, so the order's own number is used.
        Notification::assertSentTo(
            new AnonymousNotifiable,
            OrderPlacedNotification::class,
            static fn (OrderPlacedNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['sms'] === '+8801712345678',
        );
    }

    public function test_no_order_sms_goes_out_while_the_switch_is_off(): void
    {
        $variant = $this->variant();

        $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'email' => 'rafi@example.com',
            'address' => $this->address(),
            'payment_method' => 'cod',
        ])->assertCreated();

        // Email still goes; the SMS, which costs the shop, does not.
        Notification::assertSentTo(
            new AnonymousNotifiable,
            OrderPlacedNotification::class,
            static fn (OrderPlacedNotification $notification, array $channels): bool => $channels === ['mail'],
        );
    }

    public function test_checkout_requires_signing_in(): void
    {
        $this->postJson(route('api.v1.checkout.store'), [
            'address' => $this->address(),
            'payment_method' => 'cod',
        ])->assertUnauthorized();
    }

    public function test_a_customer_cancelling_their_own_order_is_logged_as_their_doing(): void
    {
        $customer = $this->customerWithCart($this->variant(100_000, stock: 10));

        $number = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.checkout.store'), ['address' => $this->address(), 'payment_method' => 'cod'])
            ->assertCreated()
            ->json('data.number');

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.orders.cancel', $number), ['reason' => 'Ordered the wrong size'])
            ->assertOk();

        $activity = Activity::query()->where('event', 'order_status')->sole();

        $this->assertSame('account', $activity->log_name);
        $this->assertTrue($activity->causer?->is($customer));
        $this->assertSame(['status' => 'cancelled'], $activity->attribute_changes?->get('attributes'));
    }
}
