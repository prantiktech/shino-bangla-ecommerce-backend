<?php

namespace Tests\Feature\Admin;

use App\Enums\ContactRuleKind;
use App\Enums\ContactRuleType;
use App\Enums\IncompleteOrderStatus;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\ContactRule;
use App\Models\IncompleteOrder;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\IncompleteOrders\IncompleteOrderService;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

/**
 * Staff see carts and Buy Now forms customers never ordered - who to ring,
 * and what they nearly bought - and record the call.
 */
class IncompleteOrderManagementTest extends ApiTestCase
{
    protected ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $category = Category::factory()->create();
        $this->variant = Product::factory()->create(['category_id' => $category->id, 'name' => 'CO2 Extinguisher'])->variants()->firstOrFail();
        $this->variant->forceFill(['price' => 100_000, 'discount_price' => null, 'sku' => 'FE-CO2', 'stock' => 10])->save();
    }

    protected function staffToken(PermissionName ...$permissions): string
    {
        return $this->tokenFor(User::factory()->withPermissions(...$permissions)->create(['name' => 'Nadia']));
    }

    /**
     * @param  array<string, mixed>  $details
     */
    protected function record(OrderSource $source, ?User $customer = null, array $details = [], int $quantity = 1): IncompleteOrder
    {
        return app(IncompleteOrderService::class)->record($source, $customer, $details, [
            ['variant_id' => $this->variant->id, 'quantity' => $quantity],
        ]);
    }

    /**
     * Districts and a delivery charge of ৳60, so an order can be placed.
     * Returns Dhaka's id.
     */
    protected function deliverable(): int
    {
        $this->seed(BangladeshLocationSeeder::class);

        $zone = ShippingZone::query()->create([
            'name' => 'Inside Dhaka', 'type' => 'inside_city', 'rate_basis' => 'flat',
            'is_default' => true, 'delivery_days_min' => 1, 'delivery_days_max' => 2,
        ]);
        $zone->rates()->create(['range_from' => 0, 'charge' => 6_000]);

        return (int) Location::query()->where('level', 'district')->where('name', 'Dhaka')->value('id');
    }

    /**
     * A visitor's Buy Now form with everything an order needs.
     */
    protected function readyRecord(int $districtId, string $phone = '+8801712345678', int $quantity = 1): IncompleteOrder
    {
        return $this->record(OrderSource::BuyNow, null, [
            'name' => 'Rafi Ahmed',
            'phone' => $phone,
            'address_line1' => 'House 12, Road 4',
            'area' => 'Dhanmondi',
            'district_id' => $districtId,
            'note' => 'Call before coming',
        ], $quantity);
    }

    protected function completer(): string
    {
        return $this->staffToken(PermissionName::IncompleteOrdersView, PermissionName::IncompleteOrdersUpdate);
    }

    public function test_the_list_shows_who_to_call_and_what_they_nearly_bought(): void
    {
        $customer = User::factory()->customer()->withPhone('+8801812345678')->create(['name' => 'Karim Uddin']);

        $signedIn = $this->record(OrderSource::Cart, $customer, quantity: 2);
        $visitor = $this->record(OrderSource::BuyNow, null, [
            'name' => 'Rafi Ahmed',
            'phone' => '+8801712345678',
            'address_line1' => 'House 12, Road 4',
            'area' => 'Dhanmondi',
        ]);

        $this->withToken($this->staffToken(PermissionName::IncompleteOrdersView))
            ->getJson(route('api.v1.admin.incomplete-orders.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            // Most recently active first.
            ->assertJsonPath('data.0.id', $visitor->id)
            ->assertJsonPath('data.0.is_logged_in', false)
            ->assertJsonPath('data.0.source', 'buy_now')
            ->assertJsonPath('data.0.customer', null)
            ->assertJsonPath('data.0.contact', ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'email' => null])
            ->assertJsonPath('data.0.address.line1', 'House 12, Road 4')
            ->assertJsonPath('data.0.address.area', 'Dhanmondi')
            ->assertJsonPath('data.1.id', $signedIn->id)
            ->assertJsonPath('data.1.is_logged_in', true)
            ->assertJsonPath('data.1.customer.id', $customer->id)
            ->assertJsonPath('data.1.contact.name', 'Karim Uddin')
            ->assertJsonPath('data.1.contact.phone', '+8801812345678')
            ->assertJsonPath('data.1.items.0.product_name', 'CO2 Extinguisher')
            ->assertJsonPath('data.1.items.0.sku', 'FE-CO2')
            ->assertJsonPath('data.1.items.0.quantity', 2)
            ->assertJsonPath('data.1.items.0.unit_price', 100_000)
            ->assertJsonPath('data.1.items.0.line_total', 200_000)
            ->assertJsonPath('data.1.subtotal', 200_000)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.statuses', ['open' => 2, 'contacted' => 0, 'converted' => 0]);
    }

    public function test_it_pages_and_filters(): void
    {
        $customer = User::factory()->customer()->withPhone('+8801812345678')->create(['name' => 'Karim Uddin']);

        $this->record(OrderSource::Cart, $customer);
        $this->record(OrderSource::BuyNow, null, ['phone' => '+8801712345678', 'name' => 'Rafi Ahmed']);
        $this->record(OrderSource::Cart, null, ['phone' => '+8801912345678']);

        $token = $this->staffToken(PermissionName::IncompleteOrdersView);
        $list = fn (array $query) => $this->withToken($token)->getJson(route('api.v1.admin.incomplete-orders.index', $query))->assertOk();

        $list(['per_page' => 2, 'page' => 2])
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 3);

        $list(['source' => 'cart'])->assertJsonCount(2, 'data');
        $list(['logged_in' => 'true'])->assertJsonCount(1, 'data')->assertJsonPath('data.0.customer.id', $customer->id);
        $list(['logged_in' => 'false'])->assertJsonCount(2, 'data');
        $list(['q' => '1712345678'])->assertJsonCount(1, 'data')->assertJsonPath('data.0.contact.name', 'Rafi Ahmed');
        // Searching reaches the account too, for a customer who typed nothing.
        $list(['q' => 'Karim'])->assertJsonCount(1, 'data')->assertJsonPath('data.0.customer.id', $customer->id);
        $list(['status' => 'contacted'])->assertJsonCount(0, 'data');
    }

    public function test_staff_mark_it_called_with_a_note_and_the_log_says_who(): void
    {
        $record = $this->record(OrderSource::BuyNow, null, ['phone' => '+8801712345678']);
        $admin = User::factory()->withRole(RoleName::SuperAdmin)->create(['name' => 'Owner']);
        $token = $this->tokenFor($admin);

        $this->withToken($token)
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), [
                'status' => 'contacted',
                'admin_note' => 'Will order on Friday after payday.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'contacted')
            ->assertJsonPath('data.admin_note', 'Will order on Friday after payday.')
            ->assertJsonPath('data.contacted_by', ['id' => $admin->id, 'name' => 'Owner']);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.activity-log.subject', ['type' => 'incomplete_order', 'id' => $record->id]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event', 'incomplete_order_updated')
            ->assertJsonPath('data.0.causer.id', $admin->id)
            ->assertJsonPath('data.0.changes.old.status', 'open')
            ->assertJsonPath('data.0.changes.new.status', 'contacted');

        // The customer coming back to it does not undo the call.
        $this->record(OrderSource::BuyNow, null, ['phone' => '+8801712345678'], quantity: 3);

        $this->assertSame(IncompleteOrderStatus::Contacted, $record->refresh()->status);
        $this->assertSame(3, $record->items()->sole()->quantity);
    }

    public function test_only_the_customer_ordering_can_convert_it(): void
    {
        $record = $this->record(OrderSource::BuyNow, null, ['phone' => '+8801712345678']);
        $token = $this->staffToken(PermissionName::IncompleteOrdersView, PermissionName::IncompleteOrdersUpdate);

        $this->withToken($token)
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), ['status' => 'converted'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $order = app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $this->variant->load('product'), 'quantity' => 1]],
            customer: null,
            contactName: 'Rafi Ahmed',
            contactPhone: '+8801712345678',
            contactEmail: null,
            shippingAddress: ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12'],
            billingAddress: null,
            districtId: null,
            paymentMethod: PaymentMethod::CashOnDelivery,
            source: OrderSource::BuyNow,
        ));

        $this->withToken($token)
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), ['status' => 'open'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->withToken($token)
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), ['admin_note' => 'Ordered after my call.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'converted')
            ->assertJsonPath('data.order', ['id' => $order->id, 'number' => $order->number])
            ->assertJsonPath('data.admin_note', 'Ordered after my call.');
    }

    public function test_one_record_can_be_opened(): void
    {
        $record = $this->record(OrderSource::Cart, null, ['phone' => '+8801712345678', 'note' => 'Call after 5pm']);

        $this->withToken($this->staffToken(PermissionName::IncompleteOrdersView))
            ->getJson(route('api.v1.admin.incomplete-orders.show', $record))
            ->assertOk()
            ->assertJsonPath('data.id', $record->id)
            ->assertJsonPath('data.note', 'Call after 5pm')
            ->assertJsonPath('data.items.0.product_name', 'CO2 Extinguisher');
    }

    public function test_it_takes_its_own_permissions(): void
    {
        $record = $this->record(OrderSource::Cart, null, ['phone' => '+8801712345678']);

        // Seeing orders is not enough to see the phone numbers of people who
        // did not order.
        $this->withToken($this->staffToken(PermissionName::OrdersView))
            ->getJson(route('api.v1.admin.incomplete-orders.index'))
            ->assertForbidden();

        $this->asFreshRequest()
            ->withToken($this->staffToken(PermissionName::IncompleteOrdersView))
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), ['status' => 'contacted'])
            ->assertForbidden();

        $this->assertSame(IncompleteOrderStatus::Open, $record->refresh()->status);
    }

    public function test_staff_put_right_the_customers_details_after_the_call(): void
    {
        $dhaka = $this->deliverable();
        $record = $this->record(OrderSource::Cart, null, ['name' => 'rafi', 'phone' => '+8801712345678']);
        $token = $this->completer();

        $this->withToken($token)
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), [
                'name' => 'Rafi Ahmed',
                'phone' => '01812345678',
                'email' => 'rafi@example.com',
                'address' => ['line1' => 'House 12, Road 4', 'area' => 'Dhanmondi', 'district_id' => $dhaka, 'postcode' => '1209'],
                'note' => 'Deliver after 5pm',
            ])
            ->assertOk()
            ->assertJsonPath('data.contact', ['name' => 'Rafi Ahmed', 'phone' => '+8801812345678', 'email' => 'rafi@example.com'])
            ->assertJsonPath('data.address.line1', 'House 12, Road 4')
            ->assertJsonPath('data.address.district', 'Dhaka')
            ->assertJsonPath('data.address.postcode', '1209')
            ->assertJsonPath('data.note', 'Deliver after 5pm')
            ->assertJsonPath('data.status', 'open');

        // Left out means left alone.
        $this->withToken($token)
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), ['email' => null])
            ->assertOk()
            ->assertJsonPath('data.contact.email', null)
            ->assertJsonPath('data.contact.name', 'Rafi Ahmed')
            ->assertJsonPath('data.address.line1', 'House 12, Road 4');

        $this->withToken($token)
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), [
                'phone' => '12345',
                'address' => ['district_id' => 999_999],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'address.district_id']);

        $this->asFreshRequest()->withToken($this->staffToken(PermissionName::ActivityLogView))
            ->getJson(route('api.v1.admin.activity-log.subject', ['type' => 'incomplete_order', 'id' => $record->id]))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.changes.old.phone', '+8801712345678')
            ->assertJsonPath('data.1.changes.new.phone', '+8801812345678');
    }

    public function test_completing_it_places_a_normal_cash_on_delivery_order_at_todays_price(): void
    {
        $record = $this->readyRecord($this->deliverable(), quantity: 2);

        // The price has gone up since the customer left.
        $this->variant->forceFill(['price' => 120_000])->save();

        $response = $this->withToken($this->completer())
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $record))
            ->assertCreated()
            ->assertJsonPath('data.status', 'converted');

        $order = Order::query()->sole();

        $response->assertJsonPath('data.order', ['id' => $order->id, 'number' => $order->number]);

        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(PaymentMethod::CashOnDelivery, $order->payment_method);
        $this->assertSame(OrderSource::BuyNow, $order->source);
        $this->assertSame('Rafi Ahmed', $order->contact_name);
        $this->assertSame('+8801712345678', $order->contact_phone);
        $this->assertSame('Dhaka', $order->shipping_address['district'] ?? null);
        $this->assertSame('Call before coming', $order->customer_note);
        $this->assertSame(240_000, $order->subtotal);
        $this->assertSame(6_000, $order->shipping_total);
        $this->assertSame(8, $this->variant->refresh()->stock, 'Stock is held as for any order.');

        $history = $order->history()->sole();
        $this->assertSame("Order placed by Nadia from incomplete order #{$record->id}", $history->note);
        $this->assertSame('Nadia', $history->user?->name);

        $record->refresh();
        $this->assertSame(IncompleteOrderStatus::Converted, $record->status);
        $this->assertNull($record->open_key);
        $this->assertSame('Nadia', $record->contactedBy?->name);

        // Now an order, its details are changed there.
        $this->withToken($this->completer())
            ->patchJson(route('api.v1.admin.incomplete-orders.update', $record), ['name' => 'Someone else'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_a_signed_in_customers_account_fills_in_what_they_did_not_type(): void
    {
        $dhaka = $this->deliverable();
        $customer = User::factory()->customer()->withPhone('+8801812345678')->create(['name' => 'Karim Uddin']);
        $record = $this->record(OrderSource::Cart, $customer, ['address_line1' => 'Flat 3B', 'district_id' => $dhaka]);

        $this->withToken($this->completer())
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $record))
            ->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame($customer->id, $order->user_id);
        $this->assertSame('Karim Uddin', $order->contact_name);
        $this->assertSame('+8801812345678', $order->contact_phone);
    }

    public function test_only_a_blocked_number_stops_staff_completing_it(): void
    {
        $dhaka = $this->deliverable();
        app(SettingsRepository::class)->update([
            SettingKey::DuplicateOrderBlock->value => true,
            SettingKey::OrderPhoneVerification->value => true,
        ]);

        // The same number ordered a minute ago, and no code was sent: neither
        // matters once staff have spoken to the customer.
        $this->readyRecord($dhaka);
        app(IncompleteOrderService::class)->complete(IncompleteOrder::query()->sole(), User::factory()->create());
        $again = $this->readyRecord($dhaka);

        $this->withToken($this->completer())
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $again))
            ->assertCreated();

        ContactRule::query()->forceCreate(['type' => ContactRuleType::Phone, 'value' => '+8801912345678', 'rule' => ContactRuleKind::Blocked]);
        $blocked = $this->readyRecord($dhaka, '+8801912345678');

        $this->withToken($this->completer())
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $blocked))
            ->assertForbidden()
            ->assertJsonPath('code', 'CUSTOMER_BLOCKED');

        $this->assertSame(IncompleteOrderStatus::Open, $blocked->refresh()->status);
        $this->assertSame(2, Order::query()->count());
        $this->assertDatabaseHas('activity_log', ['event' => 'order_refused']);
    }

    public function test_it_needs_an_address_and_products_still_on_sale(): void
    {
        $dhaka = $this->deliverable();
        $record = $this->record(OrderSource::Cart, null, ['phone' => '+8801712345678']);
        $token = $this->completer();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $record))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'address.line1', 'address.district_id'])
            ->assertJsonMissingValidationErrors('phone');

        $record->forceFill(['name' => 'Rafi Ahmed', 'address_line1' => 'House 12', 'district_id' => $dhaka])->save();
        $this->variant->forceFill(['is_active' => false])->save();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $record))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VARIANT_UNAVAILABLE')
            ->assertJsonPath('message', '"CO2 Extinguisher" is no longer on sale, so this order cannot be completed.');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(IncompleteOrderStatus::Open, $record->refresh()->status);
    }

    public function test_it_is_completed_once_only(): void
    {
        $record = $this->readyRecord($this->deliverable());
        $token = $this->completer();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $record))
            ->assertCreated();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $record))
            ->assertConflict()
            ->assertJsonPath('code', 'INCOMPLETE_ORDER_CONVERTED');

        $this->assertSame(1, Order::query()->count());
    }

    public function test_completing_it_needs_the_update_permission(): void
    {
        $record = $this->readyRecord($this->deliverable());

        $this->withToken($this->staffToken(PermissionName::IncompleteOrdersView))
            ->postJson(route('api.v1.admin.incomplete-orders.complete', $record))
            ->assertForbidden();

        $this->assertSame(0, Order::query()->count());
    }
}
