<?php

namespace Tests\Feature\Admin;

use App\Enums\IncompleteOrderStatus;
use App\Enums\OrderSource;
use App\Enums\PaymentMethod;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Category;
use App\Models\IncompleteOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\IncompleteOrders\IncompleteOrderService;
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
}
