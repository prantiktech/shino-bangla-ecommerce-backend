<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Enums\PermissionName;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * Staff change where an order goes when the customer rings with a new
 * address, from the order popup. A district in another delivery zone brings
 * that zone's delivery charge with it - unless the charge is locked, or staff
 * keep the one they agreed.
 */
class OrderAddressTest extends ApiTestCase
{
    protected ProductVariant $variant;

    protected ShippingZone $outside;

    protected int $dhaka;

    protected int $sylhet;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $category = Category::factory()->create();
        $this->variant = Product::factory()->create(['category_id' => $category->id, 'name' => 'CO2 Extinguisher'])->variants()->firstOrFail();
        $this->variant->forceFill(['price' => 100_000, 'discount_price' => null, 'sku' => 'FE-CO2', 'stock' => 50])->save();

        $this->seed(BangladeshLocationSeeder::class);
        $this->dhaka = (int) Location::query()->where('level', 'district')->where('name', 'Dhaka')->value('id');
        $this->sylhet = (int) Location::query()->where('level', 'district')->where('name', 'Sylhet')->value('id');

        // Inside Dhaka: ৳60. Everywhere else: ৳120.
        $inside = ShippingZone::query()->create(['name' => 'Inside Dhaka', 'rate_basis' => 'flat', 'delivery_days_min' => 1, 'delivery_days_max' => 2]);
        $inside->rates()->create(['range_from' => 0, 'charge' => 6_000]);
        $inside->locations()->attach($this->dhaka);

        $this->outside = ShippingZone::query()->create(['name' => 'Outside Dhaka', 'rate_basis' => 'flat', 'is_default' => true, 'delivery_days_min' => 3, 'delivery_days_max' => 5]);
        $this->outside->rates()->create(['range_from' => 0, 'charge' => 12_000]);

        $this->token = $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersUpdate)->create(['name' => 'Nadia']));
    }

    /**
     * Two extinguishers at ৳1,000, placed by staff, cash on delivery.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function placeOrder(array $overrides = []): Order
    {
        $staff = User::factory()->withPermissions(PermissionName::OrdersCreate, PermissionName::OrdersView)->create();
        $this->asFreshRequest();

        $number = $this->withToken($this->tokenFor($staff))->postJson(route('api.v1.admin.orders.store'), [
            'items' => [['variant_id' => $this->variant->id, 'quantity' => 2]],
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => ['line1' => 'House 12, Road 4', 'area' => 'Dhanmondi', 'district_id' => $this->dhaka],
            'payment_method' => 'cod',
            ...$overrides,
        ])->assertCreated()->json('data.number');

        $this->asFreshRequest();

        return Order::query()->where('number', $number)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return TestResponse<JsonResponse>
     */
    protected function changeAddress(Order $order, array $overrides = []): TestResponse
    {
        $this->asFreshRequest();

        return $this->withToken($this->token)->patchJson(route('api.v1.admin.orders.address', $order), [
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => ['line1' => 'Flat 3B, Zindabazar', 'area' => 'Zindabazar', 'district_id' => $this->sylhet, 'postcode' => '3100'],
            ...$overrides,
        ]);
    }

    public function test_staff_change_the_receiver_and_address_and_the_customers_own_details_stay(): void
    {
        $order = $this->placeOrder();

        $this->changeAddress($order, [
            'name' => 'Karim Ahmed',
            'phone' => '01812345678',
            'address' => ['line1' => 'Road 27, House 5', 'line2' => '2nd floor', 'area' => 'Gulshan', 'district_id' => $this->dhaka],
        ])
            ->assertOk()
            ->assertJsonPath('data.shipping_address.name', 'Karim Ahmed')
            ->assertJsonPath('data.shipping_address.phone', '+8801812345678')
            ->assertJsonPath('data.shipping_address.line1', 'Road 27, House 5')
            ->assertJsonPath('data.shipping_address.line2', '2nd floor')
            ->assertJsonPath('data.shipping_address.area', 'Gulshan')
            ->assertJsonPath('data.shipping_address.district', 'Dhaka')
            ->assertJsonPath('data.shipping_address.postcode', null)
            ->assertJsonPath('data.customer.name', 'Rafi Ahmed')
            ->assertJsonPath('data.customer.phone', '+8801712345678')
            ->assertJsonPath('data.totals.shipping', 6_000)
            ->assertJsonPath('data.delivery.charge_locked', false);

        $entry = Activity::query()->where('event', 'order_address')->sole();
        $this->assertSame("Order {$order->number}: delivery address changed", $entry->description);
        $this->assertSame('Nadia', $entry->causer?->getAttribute('name'));
        $this->assertSame('House 12, Road 4', $entry->attribute_changes?->get('old')['shipping_address']['line1'] ?? null);
    }

    public function test_a_district_in_another_zone_brings_that_zones_charge_and_the_total_follows(): void
    {
        $order = $this->placeOrder();
        $this->assertSame(206_000, $order->grand_total);

        app(SettingsRepository::class)->update([SettingKey::VatOnShipping->value => true, SettingKey::DefaultVatRate->value => 1_000]);

        $this->changeAddress($order)
            ->assertOk()
            ->assertJsonPath('data.shipping_address.district', 'Sylhet')
            ->assertJsonPath('data.shipping_address.division', 'Sylhet')
            ->assertJsonPath('data.delivery.zone', 'Outside Dhaka')
            ->assertJsonPath('data.delivery.days_min', 3)
            ->assertJsonPath('data.totals.subtotal', 200_000)
            ->assertJsonPath('data.totals.shipping', 12_000)
            ->assertJsonPath('data.totals.shipping_vat', 1_200)
            ->assertJsonPath('data.totals.vat', $order->vat_total + 1_200)
            ->assertJsonPath('data.totals.grand_total', 213_200)
            ->assertJsonPath('data.totals.amount_due', 213_200);

        $this->assertSame($this->sylhet, $order->refresh()->district_id);
        $this->assertSame(
            "Order {$order->number}: delivery address changed, delivery ৳60 to ৳120",
            Activity::query()->where('event', 'order_address')->sole()->description,
        );
    }

    public function test_the_charge_is_worked_out_from_the_order_as_placed_with_products_own_charges(): void
    {
        $order = $this->placeOrder();

        // Today's price has gone up, and the product now has its own ৳300 a
        // piece charge outside Dhaka.
        $this->variant->forceFill(['price' => 150_000])->save();
        $this->variant->product?->shippingCharges()->create(['shipping_zone_id' => $this->outside->id, 'charge' => 30_000]);

        $this->changeAddress($order)
            ->assertOk()
            ->assertJsonPath('data.totals.subtotal', 200_000)
            ->assertJsonPath('data.totals.shipping', 60_000)
            ->assertJsonPath('data.totals.grand_total', 260_000);
    }

    public function test_staff_can_keep_the_charge_they_agreed(): void
    {
        $order = $this->placeOrder(['shipping_charge' => 0]);

        $this->changeAddress($order, ['keep_delivery_charge' => true])
            ->assertOk()
            ->assertJsonPath('data.delivery.zone', 'Outside Dhaka')
            ->assertJsonPath('data.totals.shipping', 0)
            ->assertJsonPath('data.totals.grand_total', 200_000);
    }

    public function test_a_district_in_the_same_zone_leaves_the_charge_alone(): void
    {
        $order = $this->placeOrder(['shipping_charge' => 2_000]);

        $this->changeAddress($order, ['address' => ['line1' => 'Mirpur 10', 'district_id' => $this->dhaka]])
            ->assertOk()
            ->assertJsonPath('data.totals.shipping', 2_000);
    }

    public function test_a_paid_order_keeps_its_charge(): void
    {
        $order = $this->placeOrder(['payment_status' => 'paid']);

        $this->changeAddress($order)
            ->assertOk()
            ->assertJsonPath('data.shipping_address.district', 'Sylhet')
            ->assertJsonPath('data.delivery.zone', 'Outside Dhaka')
            ->assertJsonPath('data.delivery.charge_locked', true)
            ->assertJsonPath('data.totals.shipping', 6_000)
            ->assertJsonPath('data.totals.amount_due', 0);
    }

    public function test_an_order_booked_with_a_courier_or_finished_with_keeps_its_charge(): void
    {
        $booked = $this->placeOrder();
        Shipment::query()->forceCreate([
            'order_id' => $booked->id, 'courier' => 'steadfast', 'is_sandbox' => true, 'consignment_id' => 'C-1',
            'state' => 'booked', 'cod_amount' => $booked->grand_total, 'weight_grams' => 0,
        ]);

        $this->changeAddress($booked)
            ->assertOk()
            ->assertJsonPath('data.shipping_address.district', 'Sylhet')
            ->assertJsonPath('data.delivery.charge_locked', true)
            ->assertJsonPath('data.totals.shipping', 6_000);

        $delivered = $this->placeOrder();
        $delivered->forceFill(['status' => OrderStatus::Delivered])->save();

        $this->changeAddress($delivered)
            ->assertOk()
            ->assertJsonPath('data.delivery.charge_locked', true)
            ->assertJsonPath('data.totals.shipping', 6_000);
    }

    public function test_a_partly_paid_order_keeps_its_charge_rather_than_owe_the_customer(): void
    {
        $owed = $this->placeOrder([
            'address' => ['line1' => 'Zindabazar', 'district_id' => $this->sylhet],
            'payment_status' => 'partially_paid',
            'amount' => 210_000,
        ]);
        $this->assertSame(212_000, $owed->grand_total);

        // Inside Dhaka would make it ৳2,060, less than the ৳2,100 paid.
        $this->changeAddress($owed, ['address' => ['line1' => 'Dhanmondi', 'district_id' => $this->dhaka]])
            ->assertOk()
            ->assertJsonPath('data.delivery.charge_locked', false)
            ->assertJsonPath('data.totals.shipping', 12_000);

        $partly = $this->placeOrder(['payment_status' => 'partially_paid', 'amount' => 50_000]);

        $this->changeAddress($partly)
            ->assertOk()
            ->assertJsonPath('data.totals.shipping', 12_000)
            ->assertJsonPath('data.totals.amount_paid', 50_000)
            ->assertJsonPath('data.totals.amount_due', 162_000);
    }

    public function test_a_billing_address_that_was_the_delivery_address_follows_it(): void
    {
        $same = $this->placeOrder();
        $same->forceFill(['billing_address' => $same->shipping_address])->save();

        $this->changeAddress($same)->assertOk()->assertJsonPath('data.billing_address.district', 'Sylhet');

        $separate = $this->placeOrder();
        $separate->forceFill(['billing_address' => [...$separate->shipping_address, 'line1' => 'Office, Motijheel']])->save();

        $this->changeAddress($separate)
            ->assertOk()
            ->assertJsonPath('data.shipping_address.district', 'Sylhet')
            ->assertJsonPath('data.billing_address.line1', 'Office, Motijheel');
    }

    public function test_sending_the_same_address_changes_and_logs_nothing(): void
    {
        $order = $this->placeOrder();

        $this->changeAddress($order, ['address' => ['line1' => 'House 12, Road 4', 'area' => 'Dhanmondi', 'district_id' => $this->dhaka]])
            ->assertOk();

        $this->assertSame(0, Activity::query()->where('event', 'order_address')->count());
    }

    public function test_the_address_must_be_complete(): void
    {
        $order = $this->placeOrder();

        $this->changeAddress($order, ['name' => '', 'phone' => '12', 'address' => ['area' => 'Gulshan']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'name',
                'phone',
                'address.line1' => 'Enter the delivery address.',
                'address.district_id' => 'Choose the district, which sets the delivery charge.',
            ]);

        $this->changeAddress($order, ['address' => ['line1' => 'Somewhere', 'district_id' => 999_999]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['address.district_id']);
    }

    public function test_changing_the_address_needs_orders_update(): void
    {
        $order = $this->placeOrder();
        $this->token = $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView)->create());

        $this->changeAddress($order)->assertForbidden();
        $this->assertSame('Dhaka', $order->refresh()->shipping_address['district']);
    }

    public function test_an_unknown_order_is_not_found(): void
    {
        $this->withToken($this->token)
            ->patchJson(route('api.v1.admin.orders.address', ['order' => 999_999]), [])
            ->assertNotFound();
    }
}
