<?php

namespace Tests\Feature\Admin;

use App\Enums\ContactRuleKind;
use App\Enums\ContactRuleType;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PermissionName;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\ContactRule;
use App\Models\Coupon;
use App\Models\IncompleteOrder;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\User;
use App\Notifications\NewOrderAlert;
use App\Notifications\OrderPlacedNotification;
use App\Services\IncompleteOrders\IncompleteOrderService;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

/**
 * Staff take an order by phone, Facebook or WhatsApp and place it for the
 * customer from the orders screen - on their account when the number or
 * email is theirs, as a guest order otherwise - and the order remembers who
 * placed it.
 */
class StaffOrderTest extends ApiTestCase
{
    protected ProductVariant $variant;

    protected int $dhaka;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $category = Category::factory()->create();
        $this->variant = Product::factory()->create(['category_id' => $category->id, 'name' => 'CO2 Extinguisher'])->variants()->firstOrFail();
        $this->variant->forceFill(['price' => 100_000, 'discount_price' => null, 'sku' => 'FE-CO2', 'stock' => 10])->save();

        $this->seed(BangladeshLocationSeeder::class);

        $zone = ShippingZone::query()->create([
            'name' => 'Inside Dhaka', 'type' => 'inside_city', 'rate_basis' => 'flat',
            'is_default' => true, 'delivery_days_min' => 1, 'delivery_days_max' => 2,
        ]);
        $zone->rates()->create(['range_from' => 0, 'charge' => 6_000]);

        $this->dhaka = (int) Location::query()->where('level', 'district')->where('name', 'Dhaka')->value('id');
    }

    protected function staff(PermissionName ...$permissions): User
    {
        return User::factory()->withPermissions(...($permissions === [] ? [PermissionName::OrdersCreate, PermissionName::OrdersView] : $permissions))->create(['name' => 'Nadia']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function order(array $overrides = []): array
    {
        return [
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 2]],
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => ['line1' => 'House 12, Road 4', 'area' => 'Dhanmondi', 'district_id' => $this->dhaka],
            'payment_method' => 'cod',
            ...$overrides,
        ];
    }

    public function test_staff_place_a_cash_on_delivery_guest_order_that_names_them(): void
    {
        app(SettingsRepository::class)->update([SettingKey::OrderConfirmationSms->value => true]);
        $staff = $this->staff();

        $this->withToken($this->tokenFor($staff))
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['note' => 'Ordered on WhatsApp']))
            ->assertCreated()
            ->assertJsonPath('data.source', 'staff')
            ->assertJsonPath('data.placed_by.id', $staff->id)
            ->assertJsonPath('data.placed_by.name', 'Nadia')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.customer.is_guest', true)
            ->assertJsonPath('data.customer.phone', '+8801712345678')
            ->assertJsonPath('data.totals.subtotal', 200_000)
            ->assertJsonPath('data.totals.shipping', 6_000)
            ->assertJsonPath('data.customer_note', 'Ordered on WhatsApp')
            ->assertJsonPath('data.history.0.note', 'Order placed by Nadia from the admin panel')
            ->assertJsonPath('data.history.0.by', 'Nadia');

        $order = Order::query()->sole();
        $this->assertSame(OrderSource::Staff, $order->source);
        $this->assertSame($staff->id, $order->placed_by);
        $this->assertNull($order->user_id);
        $this->assertSame('Dhaka', $order->shipping_address['district']);
        $this->assertSame(8, $this->variant->refresh()->stock);

        Notification::assertSentTo($staff, NewOrderAlert::class);
        // The customer is told on the number staff took down.
        Notification::assertSentTo(
            new AnonymousNotifiable,
            OrderPlacedNotification::class,
            static fn (OrderPlacedNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['sms'] === '+8801712345678',
        );
    }

    public function test_the_order_goes_on_the_account_whose_mobile_number_or_email_it_is(): void
    {
        app(SettingsRepository::class)->update([SettingKey::OrderConfirmationSms->value => true]);
        $byPhone = User::factory()->customer()->withPhone('+8801712345678')->create();
        $byEmail = User::factory()->customer()->create(['email' => 'mitu@example.com']);
        $token = $this->tokenFor($this->staff());

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order())
            ->assertCreated()
            ->assertJsonPath('data.customer.id', $byPhone->id)
            ->assertJsonPath('data.customer.is_guest', false);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['phone' => '01812345678', 'email' => 'MITU@example.com']))
            ->assertCreated()
            ->assertJsonPath('data.customer.id', $byEmail->id);

        Notification::assertSentTo($byPhone, OrderPlacedNotification::class);
    }

    public function test_a_staff_members_number_never_takes_the_order(): void
    {
        $this->staff(PermissionName::OrdersView)->forceFill(['phone' => '+8801712345678'])->save();

        $this->withToken($this->tokenFor($this->staff()))
            ->postJson(route('api.v1.admin.orders.store'), $this->order())
            ->assertCreated()
            ->assertJsonPath('data.customer.id', null)
            ->assertJsonPath('data.customer.is_guest', true);
    }

    public function test_the_quote_prices_the_order_and_names_the_account_it_will_go_to(): void
    {
        $customer = User::factory()->customer()->withPhone('+8801712345678')->create(['name' => 'Rafi']);
        Coupon::query()->create(['code' => 'TEN', 'type' => 'percent', 'value' => 1000]);

        $this->withToken($this->tokenFor($this->staff()))
            ->postJson(route('api.v1.admin.orders.quote'), [
                'items' => [['variant_id' => $this->variant->id, 'quantity' => 12]],
                'phone' => '01712345678',
                'district_id' => $this->dhaka,
                'coupon_code' => 'ten',
            ])
            ->assertOk()
            ->assertJsonPath('data.customer.id', $customer->id)
            ->assertJsonPath('data.customer.name', 'Rafi')
            // Twelve is more than the ten in stock: priced, and the stock shown.
            ->assertJsonPath('data.items.0.quantity', 12)
            ->assertJsonPath('data.items.0.stock', 10)
            ->assertJsonPath('data.coupon.code', 'TEN')
            ->assertJsonPath('data.totals.subtotal', 1_200_000)
            ->assertJsonPath('data.totals.discount', 120_000)
            ->assertJsonPath('data.totals.shipping', 6_000);
    }

    public function test_an_unknown_number_is_quoted_as_a_guest(): void
    {
        $this->withToken($this->tokenFor($this->staff()))
            ->postJson(route('api.v1.admin.orders.quote'), [
                'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
                'phone' => '0171',
            ])
            ->assertOk()
            ->assertJsonPath('data.customer', null)
            ->assertJsonPath('data.totals.subtotal', 100_000);
    }

    public function test_staff_may_agree_a_different_delivery_charge_including_free_delivery(): void
    {
        app(SettingsRepository::class)->update([
            SettingKey::VatOnShipping->value => true,
            SettingKey::DefaultVatRate->value => 1000,
        ]);
        $token = $this->tokenFor($this->staff());

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.quote'), [
                'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
                'district_id' => $this->dhaka,
                'shipping_charge' => 10_000,
            ])
            ->assertOk()
            ->assertJsonPath('data.shipping.overridden', true)
            ->assertJsonPath('data.shipping.zone_name', 'Inside Dhaka')
            ->assertJsonPath('data.totals.shipping', 11_000);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['shipping_charge' => 0]))
            ->assertCreated()
            ->assertJsonPath('data.totals.shipping', 0)
            ->assertJsonPath('data.totals.shipping_vat', 0);

        $order = Order::query()->sole();
        $this->assertSame(0, $order->shipping_total);
        $this->assertSame($order->subtotal + $order->vat_total, $order->grand_total);
    }

    public function test_a_coupon_is_applied_and_counted(): void
    {
        $coupon = Coupon::query()->create(['code' => 'TEN', 'type' => 'percent', 'value' => 1000]);

        $this->withToken($this->tokenFor($this->staff()))
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['coupon_code' => 'ten']))
            ->assertCreated()
            ->assertJsonPath('data.coupon_code', 'TEN')
            ->assertJsonPath('data.totals.discount', 20_000);

        $this->assertSame(1, $coupon->refresh()->used_count);
    }

    public function test_an_order_already_paid_is_recorded_paid_and_so_confirmed(): void
    {
        $token = $this->tokenFor($this->staff());

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['payment_status' => 'paid']))
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.totals.amount_due', 0);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['payment_method' => 'cod', 'payment_status' => 'partially_paid', 'amount' => 50_000]))
            ->assertCreated()
            ->assertJsonPath('data.payment_status', 'partially_paid')
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.totals.amount_paid', 50_000);

        $this->assertSame(2, Order::query()->where('status', OrderStatus::Confirmed)->count());
    }

    public function test_a_partial_payment_must_be_less_than_the_total_and_leaves_no_order_when_it_is_not(): void
    {
        $token = $this->tokenFor($this->staff());

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['payment_status' => 'partially_paid']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['payment_status' => 'partially_paid', 'amount' => 206_000]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(10, $this->variant->refresh()->stock);
    }

    public function test_only_a_blocked_number_stops_staff(): void
    {
        app(SettingsRepository::class)->update([
            SettingKey::DuplicateOrderBlock->value => true,
            SettingKey::OrderPhoneVerification->value => true,
        ]);
        $token = $this->tokenFor($this->staff());

        // A repeat order with no code sent: neither matters once staff have
        // spoken to the customer.
        $this->withToken($token)->postJson(route('api.v1.admin.orders.store'), $this->order())->assertCreated();
        $this->withToken($token)->postJson(route('api.v1.admin.orders.store'), $this->order())->assertCreated();

        ContactRule::query()->forceCreate(['type' => ContactRuleType::Phone, 'value' => '+8801912345678', 'rule' => ContactRuleKind::Blocked]);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['phone' => '01912345678']))
            ->assertForbidden();

        User::factory()->customer()->inactive()->withPhone('+8801812345678')->create();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['phone' => '01812345678']))
            ->assertForbidden()
            ->assertJsonPath('code', 'CUSTOMER_BLOCKED');

        $this->assertSame(2, Order::query()->count());
    }

    public function test_products_must_be_on_sale_in_stock_and_within_their_quantities(): void
    {
        $token = $this->tokenFor($this->staff());

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['items' => [['variant_id' => $this->variant->id, 'quantity' => 11]]]))
            ->assertConflict()
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        // The same product twice is one line of both quantities.
        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['items' => [
                ['variant_id' => $this->variant->id, 'quantity' => 6],
                ['variant_id' => $this->variant->id, 'quantity' => 6],
            ]]))
            ->assertConflict();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order(['items' => []]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->variant->forceFill(['is_active' => false])->save();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.store'), $this->order())
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VARIANT_UNAVAILABLE');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_customers_details_and_payment_method_are_checked(): void
    {
        $this->withToken($this->tokenFor($this->staff()))
            ->postJson(route('api.v1.admin.orders.store'), $this->order([
                'name' => '',
                'phone' => '12345',
                'address' => ['line1' => ''],
                'payment_method' => 'sslcommerz',
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'phone', 'address.line1', 'address.district_id', 'payment_method']);
    }

    public function test_a_repeated_click_places_the_order_once(): void
    {
        $token = $this->tokenFor($this->staff());
        $body = $this->order(['payment_status' => 'paid']);

        $first = $this->withToken($token)->withHeader('Idempotency-Key', 'staff-order-1')
            ->postJson(route('api.v1.admin.orders.store'), $body)
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)->withHeader('Idempotency-Key', 'staff-order-1')
            ->postJson(route('api.v1.admin.orders.store'), $body)
            ->assertCreated()
            ->assertJsonPath('data.id', $first);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(8, $this->variant->refresh()->stock);
    }

    public function test_the_product_search_finds_products_on_sale_with_todays_price(): void
    {
        // A draft product is not on sale, so it is not offered.
        Product::factory()->create(['category_id' => Category::query()->value('id'), 'name' => 'CO2 Refill', 'status' => 'draft']);

        $this->withToken($this->tokenFor($this->staff()))
            ->getJson(route('api.v1.admin.orders.variants', ['q' => 'co2']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $this->variant->id)
            ->assertJsonPath('data.0.name', 'CO2 Extinguisher')
            ->assertJsonPath('data.0.price', 100_000)
            ->assertJsonPath('data.0.stock', 10);
    }

    public function test_the_list_shows_and_filters_by_who_placed_the_order(): void
    {
        $staff = $this->staff();

        $this->withToken($this->tokenFor($staff))->postJson(route('api.v1.admin.orders.store'), $this->order())->assertCreated();

        $this->asFreshRequest();

        $this->withToken($this->tokenFor($staff))
            ->getJson(route('api.v1.admin.orders.index', ['placed_by' => $staff->id]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.source', 'staff')
            ->assertJsonPath('data.0.placed_by.name', 'Nadia');

        $this->withToken($this->tokenFor($staff))
            ->getJson(route('api.v1.admin.orders.index', ['source' => 'cart']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_placing_orders_needs_the_create_permission(): void
    {
        $token = $this->tokenFor($this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate));

        $this->withToken($token)->postJson(route('api.v1.admin.orders.store'), $this->order())->assertForbidden();
        $this->withToken($token)->postJson(route('api.v1.admin.orders.quote'), ['items' => [['variant_id' => $this->variant->id, 'quantity' => 1]]])->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.orders.variants'))->assertForbidden();

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_completed_incomplete_order_also_remembers_who_placed_it(): void
    {
        $staff = $this->staff();
        $record = app(IncompleteOrderService::class)->record(OrderSource::BuyNow, null, [
            'name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'address_line1' => 'House 12', 'district_id' => $this->dhaka,
        ], [['variant_id' => $this->variant->id, 'quantity' => 1]]);

        $order = app(IncompleteOrderService::class)->complete($record, $staff);

        $this->assertSame($staff->id, $order->placed_by);
        $this->assertSame(OrderSource::BuyNow, $order->source);
    }

    public function test_the_storefront_cannot_report_an_incomplete_order_as_placed_by_staff(): void
    {
        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'staff',
            'phone' => '01712345678',
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('source');

        $this->assertSame(0, IncompleteOrder::query()->count());
    }
}
