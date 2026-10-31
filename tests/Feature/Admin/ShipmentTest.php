<?php

namespace Tests\Feature\Admin;

use App\Enums\CourierName;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PermissionName;
use App\Enums\ShipmentState;
use App\Models\Category;
use App\Models\CourierAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Orders\OrderStatusService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * Sending orders with a courier and following them home: what each courier is
 * sent, what stops a bad booking, and how the courier's word moves the order.
 */
class ShipmentTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function variant(int $stock = 10): ProductVariant
    {
        $category = Category::factory()->create(['vat_rate_bp' => 0]);
        $variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => 100_000, 'stock' => $stock])->save();

        return $variant->load('product');
    }

    protected function order(OrderStatus $status = OrderStatus::Packed, ?User $customer = null, ?ProductVariant $variant = null): Order
    {
        $order = app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $variant ?? $this->variant(), 'quantity' => 2]],
            customer: $customer,
            contactName: 'Rafi Ahmed',
            contactPhone: '+8801712345678',
            contactEmail: null,
            shippingAddress: ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12, Road 5', 'area' => 'Dhanmondi', 'district' => 'Dhaka'],
            billingAddress: null,
            districtId: null,
            paymentMethod: PaymentMethod::CashOnDelivery,
            source: OrderSource::BuyNow,
        ));

        $steps = [OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Packed, OrderStatus::Shipped];

        foreach ($steps as $step) {
            if ($order->status === $status) {
                break;
            }

            app(OrderStatusService::class)->transition($order, $step);
        }

        return $order->refresh();
    }

    /**
     * @param  array<string, string>  $credentials
     * @param  array<string, int>  $options
     */
    protected function switchOn(CourierName $courier, array $credentials, array $options = [], bool $sandbox = false): void
    {
        CourierAccount::for($courier)->forceFill([
            'is_enabled' => true,
            'is_sandbox' => $sandbox,
            'credentials' => $credentials,
            'options' => $options,
        ])->save();
    }

    protected function steadfast(): void
    {
        $this->switchOn(CourierName::Steadfast, ['api_key' => 'sf-key', 'secret_key' => 'sf-secret']);
    }

    protected function pathao(): void
    {
        $this->switchOn(CourierName::Pathao, ['client_id' => '7', 'client_secret' => 'p-secret', 'username' => 'shop@example.com', 'password' => 'p-pass'], ['store_id' => 4321], sandbox: true);
    }

    protected function redx(): void
    {
        $this->switchOn(CourierName::Redx, ['access_token' => 'rx-token'], ['pickup_store_id' => 55]);
    }

    protected function packer(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersFulfil)->create());
    }

    protected function shipment(Order $order, CourierName $courier, string $consignmentId = 'C-1'): Shipment
    {
        $shipment = new Shipment;
        $shipment->forceFill([
            'order_id' => $order->id,
            'courier' => $courier,
            'consignment_id' => $consignmentId,
            'tracking_code' => 'TRK1',
            'state' => ShipmentState::InTransit,
            'cod_amount' => $order->grand_total,
            'weight_grams' => 500,
        ])->save();

        return $shipment;
    }

    protected function webhook(CourierName $courier): string
    {
        return route('api.v1.couriers.webhook', ['courier' => $courier->value, 'secret' => CourierAccount::for($courier)->webhook_secret]);
    }

    public function test_a_packed_order_is_booked_with_steadfast_and_marked_shipped(): void
    {
        $this->steadfast();
        $order = $this->order();

        Http::fake(['*/create_order' => Http::response([
            'status' => 200,
            'message' => 'Consignment has been created successfully.',
            'consignment' => ['consignment_id' => 1424107, 'invoice' => $order->number, 'tracking_code' => '15BAEB8A', 'status' => 'in_review'],
        ])]);

        $this->withToken($this->packer())
            ->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'steadfast', 'note' => 'Call before coming'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'shipped')
            ->assertJsonPath('data.shipment.courier', 'steadfast')
            ->assertJsonPath('data.shipment.consignment_id', '1424107')
            ->assertJsonPath('data.shipment.tracking_code', '15BAEB8A')
            ->assertJsonPath('data.shipment.tracking_url', 'https://steadfast.com.bd/t/15BAEB8A')
            ->assertJsonPath('data.shipment.state', 'booked')
            ->assertJsonPath('data.shipment.cod_amount', $order->grand_total);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://portal.packzy.com/api/v1/create_order'
            && $request->hasHeader('Api-Key', 'sf-key')
            && $request->hasHeader('Secret-Key', 'sf-secret')
            && $request['invoice'] === $order->number
            && $request['recipient_phone'] === '01712345678'
            && $request['recipient_address'] === 'House 12, Road 5, Dhanmondi, Dhaka'
            && $request['cod_amount'] === intdiv($order->grand_total + 50, 100)
            && $request['note'] === 'Call before coming');

        $this->assertSame(OrderStatus::Shipped, $order->refresh()->status);
        $this->assertSame('Sent with Steadfast, consignment 1424107', $order->history()->reorder('id', 'desc')->value('note'));
        $this->assertSame(1, Activity::query()->where('event', 'shipment_booked')->count());
    }

    public function test_only_a_packed_order_not_yet_booked_can_be_sent(): void
    {
        $this->steadfast();
        $token = $this->packer();

        Http::fake(['*/create_order' => Http::response(['status' => 200, 'consignment' => ['consignment_id' => 1, 'tracking_code' => 'A']])]);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $this->order(OrderStatus::Processing)), ['courier' => 'steadfast'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_NOT_SHIPPABLE');

        $order = $this->order();

        $this->withToken($token)->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'steadfast'])->assertCreated();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'steadfast'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_NOT_SHIPPABLE')
            ->assertJsonPath('message', 'This order has already been sent with Steadfast (consignment 1).');

        Http::assertSentCount(1);
    }

    public function test_a_courier_that_is_off_or_says_no_leaves_the_order_packed(): void
    {
        $order = $this->order();
        $token = $this->packer();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'steadfast'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'COURIER_UNAVAILABLE');

        $this->steadfast();

        Http::fake(['*/create_order' => Http::response(['status' => 400, 'errors' => ['recipient_phone' => ['The recipient phone must be 11 digits.']]])]);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'steadfast'])
            ->assertStatus(502)
            ->assertJsonPath('code', 'COURIER_REQUEST_FAILED')
            ->assertJsonPath('message', 'Steadfast refused the request: The recipient phone must be 11 digits.');

        $this->assertSame(OrderStatus::Packed, $order->refresh()->status);
        $this->assertSame(0, Shipment::query()->count());
    }

    public function test_cash_to_collect_defaults_to_nothing_once_the_order_is_paid(): void
    {
        $this->steadfast();
        $order = $this->order();
        $order->forceFill(['payment_status' => PaymentStatus::Paid, 'amount_paid' => $order->grand_total])->save();

        Http::fake(['*/create_order' => Http::response(['status' => 200, 'consignment' => ['consignment_id' => 9, 'tracking_code' => 'B']])]);

        $this->withToken($this->packer())
            ->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'steadfast'])
            ->assertCreated()
            ->assertJsonPath('data.shipment.cod_amount', 0);

        Http::assertSent(static fn (Request $request): bool => $request['cod_amount'] === 0);

        // More than the order is worth is refused before any courier is asked.
        $this->withToken($this->packer())
            ->postJson(route('api.v1.admin.orders.shipment.store', $this->order()), ['courier' => 'steadfast', 'cod_amount' => 999_999_999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cod_amount');
    }

    public function test_pathao_signs_in_once_and_books_to_the_picked_zone(): void
    {
        $this->pathao();
        $token = $this->packer();

        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::response(['token_type' => 'Bearer', 'expires_in' => 432000, 'access_token' => 'pathao-access']),
            '*/aladdin/api/v1/orders' => Http::sequence()
                ->push(['code' => 200, 'type' => 'success', 'data' => ['consignment_id' => 'DL121224VS8TTJ', 'merchant_order_id' => 'x', 'order_status' => 'Pending', 'delivery_fee' => 60]])
                ->push(['code' => 200, 'type' => 'success', 'data' => ['consignment_id' => 'DL121224VS8TTK', 'order_status' => 'Pending', 'delivery_fee' => 60]]),
        ]);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $this->order()), ['courier' => 'pathao'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['city_id', 'zone_id']);

        $order = $this->order();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'pathao', 'city_id' => 1, 'zone_id' => 298, 'weight_kg' => 1.2])
            ->assertCreated()
            ->assertJsonPath('data.shipment.consignment_id', 'DL121224VS8TTJ')
            ->assertJsonPath('data.shipment.delivery_charge', 6000)
            ->assertJsonPath('data.shipment.is_sandbox', true)
            ->assertJsonPath('data.shipment.tracking_url', null)
            ->assertJsonPath('data.shipment.delivery_area', ['city_id' => 1, 'zone_id' => 298]);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://courier-api-sandbox.pathao.com/aladdin/api/v1/orders'
            && $request->hasHeader('Authorization', 'Bearer pathao-access')
            && $request['store_id'] === 4321
            && $request['merchant_order_id'] === $order->number
            && $request['recipient_city'] === 1
            && $request['recipient_zone'] === 298
            && $request['item_weight'] === '1.2'
            && $request['item_quantity'] === 2
            && $request['delivery_type'] === 48
            && $request['amount_to_collect'] === intdiv($order->grand_total + 50, 100));

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $this->order()), ['courier' => 'pathao', 'city_id' => 1, 'zone_id' => 298])
            ->assertCreated();

        Http::assertSentCount(3);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/issue-token')
            && $request['grant_type'] === 'password'
            && $request['username'] === 'shop@example.com');
    }

    public function test_pathao_is_signed_in_again_when_it_stops_accepting_the_token(): void
    {
        $this->pathao();

        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::sequence()
                ->push(['expires_in' => 432000, 'access_token' => 'old-token'])
                ->push(['expires_in' => 432000, 'access_token' => 'new-token']),
            '*/aladdin/api/v1/city-list' => Http::sequence()
                ->push(['message' => 'Unauthorized'], 401)
                ->push(['data' => ['data' => [['city_id' => 1, 'city_name' => 'Dhaka'], ['city_id' => 2, 'city_name' => 'Chittagong']]]]),
            '*/aladdin/api/v1/cities/1/zone-list' => Http::response(['data' => ['data' => [['zone_id' => 298, 'zone_name' => 'Dhanmondi']]]]),
        ]);

        $token = $this->packer();

        $this->withToken($token)
            ->getJson(route('api.v1.admin.couriers.areas', 'pathao'))
            ->assertOk()
            ->assertExactJson(['data' => [['id' => 1, 'name' => 'Dhaka'], ['id' => 2, 'name' => 'Chittagong']]]);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.couriers.areas', ['courier' => 'pathao', 'city_id' => 1]))
            ->assertOk()
            ->assertExactJson(['data' => [['id' => 298, 'name' => 'Dhanmondi']]]);

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/zone-list')
            && $request->hasHeader('Authorization', 'Bearer new-token'));
    }

    public function test_redx_is_sent_the_area_name_from_its_own_list(): void
    {
        $this->redx();
        $token = $this->packer();

        Http::fake([
            '*/v1.0.0-beta/areas' => Http::response(['areas' => [
                ['id' => 1, 'name' => 'Mirpur DOHS', 'post_code' => '1216', 'division_name' => 'Dhaka', 'district_name' => 'Dhaka', 'zone_id' => 1],
                ['id' => 2, 'name' => 'Dhanmondi', 'post_code' => '1205', 'division_name' => 'Dhaka', 'district_name' => 'Dhaka', 'zone_id' => 1],
            ]]),
            '*/v1.0.0-beta/parcel' => Http::response(['tracking_id' => '21A427TU4BN3R']),
        ]);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.couriers.areas', ['courier' => 'redx', 'q' => 'dhanm']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 2);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $this->order()), ['courier' => 'redx', 'area_id' => 999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('area_id');

        $order = $this->order();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'redx', 'area_id' => 2, 'weight_kg' => 0.75])
            ->assertCreated()
            ->assertJsonPath('data.shipment.consignment_id', '21A427TU4BN3R')
            ->assertJsonPath('data.shipment.weight_grams', 750)
            ->assertJsonPath('data.shipment.tracking_url', 'https://redx.com.bd/track-parcel/?trackingId=21A427TU4BN3R');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://openapi.redx.com.bd/v1.0.0-beta/parcel'
            && $request->hasHeader('API-ACCESS-TOKEN', 'Bearer rx-token')
            && $request['delivery_area'] === 'Dhanmondi'
            && $request['delivery_area_id'] === 2
            && $request['parcel_weight'] === 750
            && $request['pickup_store_id'] === 55
            && $request['merchant_invoice_id'] === $order->number
            && $request['cash_collection_amount'] === (string) intdiv($order->grand_total + 50, 100));
    }

    public function test_after_a_partial_payment_the_rider_collects_only_what_is_still_due(): void
    {
        $this->steadfast();
        $order = $this->order();
        app(OrderStatusService::class)->markPartiallyPaid($order, 50_000);

        Http::fake(['*/create_order' => Http::response(['status' => 200, 'consignment' => ['consignment_id' => 10, 'tracking_code' => 'C']])]);

        $this->withToken($this->packer())
            ->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'steadfast'])
            ->assertCreated()
            ->assertJsonPath('data.shipment.cod_amount', 150_000);

        // Steadfast takes taka.
        Http::assertSent(static fn (Request $request): bool => $request['cod_amount'] === 1500);
    }

    public function test_a_partly_paid_order_is_paid_once_the_rider_collects_the_rest(): void
    {
        $this->steadfast();
        $order = $this->order(OrderStatus::Shipped);
        app(OrderStatusService::class)->markPartiallyPaid($order, 50_000);
        $this->shipment($order, CourierName::Steadfast, '5150');

        Http::fake(['*/status_by_cid/5150' => Http::response(['status' => 200, 'delivery_status' => 'delivered'])]);

        $this->postJson($this->webhook(CourierName::Steadfast), ['consignment_id' => 5150, 'status' => 'delivered'])->assertStatus(202);

        $order->refresh();

        $this->assertSame(OrderStatus::Delivered, $order->status);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame($order->grand_total, $order->amount_paid);
        $this->assertSame(0, $order->amountDue());
    }

    public function test_delivered_moves_the_order_on_and_marks_the_cash_collected(): void
    {
        $this->steadfast();
        $order = $this->order(OrderStatus::Shipped);
        $this->shipment($order, CourierName::Steadfast, '1424107');

        Http::fake(['*/status_by_cid/1424107' => Http::response(['status' => 200, 'delivery_status' => 'delivered'])]);

        $this->postJson($this->webhook(CourierName::Steadfast), [
            'notification_type' => 'delivery_status',
            'consignment_id' => 1424107,
            'status' => 'delivered',
        ])->assertStatus(202);

        $order->refresh();

        $this->assertSame(OrderStatus::Delivered, $order->status);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('Delivered by Steadfast', $order->history()->reorder('id', 'desc')->value('note'));

        $shipment = Shipment::query()->sole();
        $this->assertSame(ShipmentState::Delivered, $shipment->state);
        $this->assertNotNull($shipment->finished_at);

        $this->assertSame(1, Activity::query()->where('event', 'shipment_status')->where('log_name', 'system')->count());
        $this->assertSame(1, Activity::query()->where('event', 'payment_status')->where('log_name', 'system')->count());
    }

    public function test_nothing_in_a_webhook_is_believed_without_asking_the_courier(): void
    {
        $this->steadfast();
        $order = $this->order(OrderStatus::Shipped);
        $this->shipment($order, CourierName::Steadfast, '77');

        Http::fake(['*/status_by_cid/77' => Http::response(['status' => 200, 'delivery_status' => 'delivered_approval_pending'])]);

        // The webhook claims delivered; the courier says it is only a rider's
        // report waiting for approval.
        $this->postJson($this->webhook(CourierName::Steadfast), ['consignment_id' => 77, 'status' => 'delivered'])->assertStatus(202);

        $this->assertSame(OrderStatus::Shipped, $order->refresh()->status);
        $this->assertSame('delivered_approval_pending', Shipment::query()->sole()->courier_status);

        // A wrong secret is answered as if the address did not exist.
        $this->postJson(route('api.v1.couriers.webhook', ['courier' => 'steadfast', 'secret' => 'guess']), ['consignment_id' => 77])
            ->assertNotFound();

        Http::assertSentCount(1);
    }

    public function test_a_returned_parcel_returns_the_order_and_its_stock(): void
    {
        $this->redx();
        $variant = $this->variant(stock: 10);
        $order = $this->order(OrderStatus::Shipped, variant: $variant);
        $this->shipment($order, CourierName::Redx, '21A427TU4BN3R');

        $this->assertSame(8, $variant->refresh()->stock);

        Http::fake(['*/parcel/info/21A427TU4BN3R' => Http::response(['parcel' => ['tracking_id' => '21A427TU4BN3R', 'status' => 'returned', 'charge' => 60]])]);

        $this->postJson($this->webhook(CourierName::Redx), ['tracking_number' => '21A427TU4BN3R', 'status' => 'returned'])->assertStatus(202);

        $this->assertSame(OrderStatus::Returned, $order->refresh()->status);
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertSame(10, $variant->refresh()->stock);
        $this->assertSame(6000, Shipment::query()->sole()->delivery_charge);
    }

    public function test_partly_delivered_leaves_the_payment_to_staff(): void
    {
        $this->steadfast();
        $order = $this->order(OrderStatus::Shipped);
        $this->shipment($order, CourierName::Steadfast, '88');

        Http::fake(['*/status_by_cid/88' => Http::response(['status' => 200, 'delivery_status' => 'partial_delivered'])]);

        $this->withToken($this->packer())
            ->postJson(route('api.v1.admin.orders.shipment.sync', $order))
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.shipment.state', 'partly_delivered');
    }

    public function test_pathao_webhooks_get_the_handshake_pathao_requires(): void
    {
        $this->pathao();

        $this->postJson($this->webhook(CourierName::Pathao), ['event' => 'webhook_integration'])
            ->assertStatus(202)
            ->assertHeader('X-Pathao-Merchant-Webhook-Integration-Secret', 'f3992ecc-59da-4cbe-a049-a13da2018d51');
    }

    public function test_the_schedule_asks_about_every_parcel_still_on_the_road(): void
    {
        $this->steadfast();

        $onTheRoad = $this->order(OrderStatus::Shipped);
        $this->shipment($onTheRoad, CourierName::Steadfast, '100');

        $finished = $this->shipment($this->order(OrderStatus::Shipped), CourierName::Steadfast, '200');
        $finished->forceFill(['state' => ShipmentState::Delivered, 'finished_at' => now()])->save();

        Http::fake(['*/status_by_cid/*' => Http::response(['status' => 200, 'delivery_status' => 'delivered'])]);

        $this->assertSame(0, Artisan::call('shipments:sync'));

        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/status_by_cid/100'));
        $this->assertSame(OrderStatus::Delivered, $onTheRoad->refresh()->status);
    }

    public function test_the_customer_sees_where_to_follow_the_parcel(): void
    {
        $customer = User::factory()->create();
        $order = $this->order(OrderStatus::Shipped, customer: $customer);
        $this->shipment($order, CourierName::Steadfast, '1424107');

        $this->withToken($this->tokenFor($customer))
            ->getJson(route('api.v1.me.orders.show', $order->number))
            ->assertOk()
            ->assertJsonPath('data.tracking', [
                'courier' => 'Steadfast',
                'tracking_code' => 'TRK1',
                'tracking_url' => 'https://steadfast.com.bd/t/TRK1',
            ]);
    }

    public function test_shipping_needs_the_fulfil_permission(): void
    {
        $this->steadfast();
        $order = $this->order();
        $viewer = $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView)->create());

        $this->withToken($viewer)->postJson(route('api.v1.admin.orders.shipment.store', $order), ['courier' => 'steadfast'])->assertForbidden();
        $this->withToken($viewer)->getJson(route('api.v1.admin.couriers.available'))->assertForbidden();
        $this->withToken($viewer)->getJson(route('api.v1.admin.couriers.areas', 'redx'))->assertForbidden();
    }

    public function test_scanning_a_packed_order_books_it_with_the_chosen_courier(): void
    {
        $this->steadfast();
        $order = $this->order();
        $token = $this->packer();

        Http::fake(['*/create_order' => Http::response(['status' => 200, 'consignment' => ['consignment_id' => 555, 'tracking_code' => 'SCAN1']])]);

        // Scanners can add spaces or send lower case.
        $this->withToken($token)
            ->postJson(route('api.v1.admin.shipments.scan'), ['courier' => 'steadfast', 'number' => ' '.strtolower($order->number).' '])
            ->assertCreated()
            ->assertJsonPath('data.result', 'shipped')
            ->assertJsonPath('data.order.status', 'shipped')
            ->assertJsonPath('data.order.shipment.consignment_id', '555');

        // The same parcel scanned twice is not booked twice.
        $this->withToken($token)
            ->postJson(route('api.v1.admin.shipments.scan'), ['courier' => 'steadfast', 'number' => $order->number])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_NOT_SHIPPABLE');

        $this->withToken($token)
            ->postJson(route('api.v1.admin.shipments.scan'), ['courier' => 'steadfast', 'number' => $this->order(OrderStatus::Processing)->number])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_NOT_SHIPPABLE');

        $this->withToken($token)
            ->postJson(route('api.v1.admin.shipments.scan'), ['courier' => 'steadfast', 'number' => 'NO-SUCH-ORDER'])
            ->assertNotFound();

        Http::assertSentCount(1);
    }

    public function test_a_scan_for_pathao_asks_for_the_area_first(): void
    {
        $this->pathao();
        $order = $this->order();
        $token = $this->packer();

        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::response(['expires_in' => 432000, 'access_token' => 'pathao-access']),
            '*/aladdin/api/v1/orders' => Http::response(['data' => ['consignment_id' => 'DL1', 'order_status' => 'Pending', 'delivery_fee' => 60]]),
        ]);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.shipments.scan'), ['courier' => 'pathao', 'number' => $order->number])
            ->assertOk()
            ->assertJsonPath('data.result', 'needs_area')
            ->assertJsonPath('data.missing', ['city_id', 'zone_id'])
            ->assertJsonPath('data.order.number', $order->number);

        Http::assertNothingSent();
        $this->assertSame(OrderStatus::Packed, $order->refresh()->status);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.shipments.scan'), ['courier' => 'pathao', 'number' => $order->number, 'city_id' => 1, 'zone_id' => 298])
            ->assertCreated()
            ->assertJsonPath('data.result', 'shipped')
            ->assertJsonPath('data.order.shipment.consignment_id', 'DL1');
    }

    public function test_a_scan_without_a_courier_ships_it_by_hand(): void
    {
        $order = $this->order();

        $this->withToken($this->packer())
            ->postJson(route('api.v1.admin.shipments.scan'), ['number' => $order->number])
            ->assertCreated()
            ->assertJsonPath('data.order.status', 'shipped')
            ->assertJsonPath('data.order.shipment', null);

        $this->assertSame('Shipped by hand (scanned)', $order->history()->reorder('id', 'desc')->value('note'));
    }

    public function test_scanning_a_return_puts_the_order_and_its_stock_back(): void
    {
        $variant = $this->variant(stock: 10);
        $shipped = $this->order(OrderStatus::Shipped, variant: $variant);
        $shipment = $this->shipment($shipped, CourierName::Steadfast, '901');
        $this->assertSame(8, $variant->refresh()->stock);

        $returner = $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersRefund)->create());

        $this->withToken($returner)
            ->postJson(route('api.v1.admin.returns.scan'), ['number' => $shipped->number, 'note' => 'Customer refused'])
            ->assertOk()
            ->assertJsonPath('data.result', 'returned')
            ->assertJsonPath('data.order.status', 'returned');

        $this->assertSame(10, $variant->refresh()->stock);
        $this->assertSame(ShipmentState::Returned, $shipment->refresh()->state);
        $this->assertNotNull($shipment->finished_at);

        // A delivered order can come back too; a packed one has nothing to return.
        $delivered = $this->order(OrderStatus::Shipped);
        app(OrderStatusService::class)->transition($delivered, OrderStatus::Delivered);

        $this->withToken($returner)->postJson(route('api.v1.admin.returns.scan'), ['number' => $delivered->number])->assertOk();

        $this->withToken($returner)
            ->postJson(route('api.v1.admin.returns.scan'), ['number' => $this->order()->number])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_ORDER_TRANSITION');

        // Shipping is not the same job as taking returns.
        $this->asFreshRequest()->withToken($this->packer())
            ->postJson(route('api.v1.admin.returns.scan'), ['number' => $shipped->number])
            ->assertForbidden();
    }

    public function test_the_order_list_filters_by_product_and_courier(): void
    {
        $sent = $this->order(OrderStatus::Shipped);
        $this->shipment($sent, CourierName::Redx, 'RX1');
        $this->order();

        $product = $sent->items()->firstOrFail();
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView)->create());

        $this->withToken($token)
            ->getJson(route('api.v1.admin.orders.index', ['courier' => 'redx']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.shipment.courier', 'redx')
            ->assertJsonPath('data.0.shipment.consignment_id', 'RX1');

        $this->withToken($token)
            ->getJson(route('api.v1.admin.orders.index', ['product' => $product->sku]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', $sent->number);
    }

    public function test_the_invoice_carries_the_order_number_as_a_barcode(): void
    {
        $order = $this->order();

        $html = (fn (): string => $this->html($order))->call(app(\App\Services\Orders\InvoiceRenderer::class));

        $this->assertStringContainsString('<barcode code="'.$order->number.'" type="C128B"', $html);

        $this->withToken($this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView)->create()))
            ->get(route('api.v1.admin.orders.invoice', $order))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
