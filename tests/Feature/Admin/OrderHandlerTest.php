<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Orders\OrderStatusService;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

/**
 * The orders list says who created each order - the website, or the member
 * of staff who placed it - and who last handled it: the last member of staff
 * to move it on or change its payment.
 */
class OrderHandlerTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function order(?User $customer = null, ?User $placedBy = null): Order
    {
        $category = Category::factory()->create(['vat_rate_bp' => 0]);
        $variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => 100_000, 'stock' => 10])->save();

        return app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $variant->load('product'), 'quantity' => 1]],
            customer: $customer,
            contactName: 'Rafi Ahmed',
            contactPhone: '+8801712345678',
            contactEmail: null,
            shippingAddress: ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12'],
            billingAddress: null,
            districtId: null,
            paymentMethod: PaymentMethod::CashOnDelivery,
            source: $placedBy === null ? OrderSource::Cart : OrderSource::Staff,
            placedBy: $placedBy,
        ));
    }

    public function test_the_last_member_of_staff_to_move_an_order_on_is_who_handled_it(): void
    {
        $nadia = User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersUpdate, PermissionName::OrdersFulfil)->create(['name' => 'Nadia']);
        $karim = User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersUpdate, PermissionName::OrdersFulfil)->create(['name' => 'Karim']);
        $order = $this->order();

        $this->assertNull($order->handled_by);

        $this->withToken($this->tokenFor($nadia))
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'confirmed'])
            ->assertOk()
            ->assertJsonPath('data.handled_by.name', 'Nadia');

        $this->asFreshRequest()->withToken($this->tokenFor($karim))
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'processing'])
            ->assertOk()
            ->assertJsonPath('data.handled_by.id', $karim->id)
            ->assertJsonPath('data.handled_by.name', 'Karim');

        $this->assertNotNull($order->refresh()->handled_at);
    }

    public function test_a_payment_change_by_staff_counts_as_handling_it(): void
    {
        $nadia = User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersUpdate)->create(['name' => 'Nadia']);
        $order = $this->order();

        $this->withToken($this->tokenFor($nadia))
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'paid'])
            ->assertOk()
            ->assertJsonPath('data.handled_by.name', 'Nadia');

        $order->forceFill(['handled_by' => null])->save();
        app(OrderStatusService::class)->changePaymentStatus($order, PaymentStatus::Unpaid, $nadia);

        $this->assertSame($nadia->id, $order->refresh()->handled_by);
    }

    public function test_the_customer_and_the_system_never_count_as_handling_it(): void
    {
        $customer = User::factory()->customer()->create();
        $statuses = app(OrderStatusService::class);

        $cancelled = $this->order($customer);
        $statuses->transition($cancelled, OrderStatus::Cancelled, $customer, 'Changed my mind');

        $expired = $this->order();
        $statuses->transition($expired, OrderStatus::Cancelled, null, 'Payment was not completed in time');

        $collected = $this->order();
        $statuses->changePaymentStatus($collected, PaymentStatus::Paid, null, 'Cash collected by courier');

        $this->assertSame(0, Order::query()->whereNotNull('handled_by')->count());
    }

    public function test_the_list_says_who_created_and_who_handled_each_order(): void
    {
        $owner = User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersUpdate)->create(['name' => 'Nadia']);
        $website = $this->order();
        $staffOrder = $this->order(placedBy: $owner);
        app(OrderStatusService::class)->transition($staffOrder, OrderStatus::Confirmed, $owner);

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->withToken($this->tokenFor($owner))
            ->getJson(route('api.v1.admin.orders.index'))
            ->assertOk()
            ->json('data');

        $byId = array_column($rows, null, 'id');
        $this->assertNull($byId[$website->id]['placed_by']);
        $this->assertNull($byId[$website->id]['handled_by']);
        $this->assertSame('Nadia', $byId[$staffOrder->id]['placed_by']['name']);
        $this->assertSame('Nadia', $byId[$staffOrder->id]['handled_by']['name']);
        $this->assertNotNull($byId[$staffOrder->id]['handled_by']['at']);

        $this->withToken($this->tokenFor($owner))
            ->getJson(route('api.v1.admin.orders.index', ['handled_by' => $owner->id]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $staffOrder->id);
    }
}
