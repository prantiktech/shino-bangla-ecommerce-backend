<?php

namespace Tests\Feature\Shop;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentState;
use App\Enums\PaymentStatus;
use App\Enums\PermissionName;
use App\Enums\RefundState;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Refund;
use App\Models\User;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Orders\OrderStatusService;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * Paying online, and everything that can go wrong on the way back.
 *
 * The gateway is faked throughout: what matters is that this application only
 * ever believes the validation API, and believes it exactly once.
 */
class SslCommerzPaymentTest extends ApiTestCase
{
    protected Location $district;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->seed(BangladeshLocationSeeder::class);

        $this->district = Location::query()->where('level', 'district')->where('name', 'Dhaka')->sole();

        config([
            'services.sslcommerz.store_id' => 'teststore',
            'services.sslcommerz.store_password' => 'testpass',
            'services.sslcommerz.sandbox' => true,
        ]);
    }

    protected function variant(int $stock = 10): ProductVariant
    {
        $category = Category::factory()->create(['vat_rate_bp' => 0]);
        $variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => 100_000, 'stock' => $stock])->save();

        return $variant->load('product');
    }

    protected function order(?ProductVariant $variant = null, int $quantity = 1): Order
    {
        return app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $variant ?? $this->variant(), 'quantity' => $quantity]],
            customer: null,
            contactName: 'Rafi Ahmed',
            contactPhone: '+8801712345678',
            contactEmail: null,
            shippingAddress: ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12', 'district' => 'Dhaka'],
            billingAddress: null,
            districtId: null,
            paymentMethod: PaymentMethod::SslCommerz,
            source: OrderSource::BuyNow,
        ));
    }

    /**
     * The gateway agreeing to open a payment session.
     */
    protected function fakeSession(): void
    {
        Http::fake([
            '*gwprocess*' => Http::response([
                'status' => 'SUCCESS',
                'sessionkey' => 'session-key-1',
                'GatewayPageURL' => 'https://sandbox.sslcommerz.com/EasyCheckOut/testcde123',
            ]),
        ]);
    }

    /**
     * The validation API's answer for a payment that went through.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function fakeValidation(Payment $payment, array $overrides = []): void
    {
        Http::fake([
            '*validationserverAPI*' => Http::response([
                'status' => 'VALID',
                'tran_id' => $payment->tran_id,
                'amount' => number_format($payment->amount / 100, 2, '.', ''),
                'currency' => 'BDT',
                'val_id' => 'val-1',
                'bank_tran_id' => 'bank-1',
                'card_type' => 'VISA-Dutch Bangla',
                'card_issuer' => 'Test Bank',
                ...$overrides,
            ]),
        ]);
    }

    protected function startedPayment(?Order $order = null): Payment
    {
        $this->fakeSession();
        $order ??= $this->order();

        $this->postJson(route('api.v1.orders.pay', $order->number), ['phone' => '01712345678'])
            ->assertOk();

        return $order->payments()->sole();
    }

    public function test_placing_an_online_order_hands_back_a_gateway_page(): void
    {
        $this->fakeSession();
        $variant = $this->variant();

        $response = $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => ['name' => 'Rafi Ahmed', 'phone' => '01712345678', 'line1' => 'House 12', 'district_id' => $this->district->id],
            'payment_method' => 'sslcommerz',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', OrderStatus::Pending->value)
            ->assertJsonPath('data.payment_status', PaymentStatus::Pending->value)
            ->assertJsonPath('payment.gateway_url', 'https://sandbox.sslcommerz.com/EasyCheckOut/testcde123');

        $payment = Payment::query()->sole();

        $this->assertSame(PaymentState::Initiated, $payment->state);
        $this->assertSame(100_000, $payment->amount, 'The session is opened for the order total.');
        $this->assertArrayNotHasKey('sessionkey', (array) $payment->payload, 'Credentials must not be kept on the row.');
    }

    public function test_an_order_is_confirmed_only_after_the_gateway_is_asked(): void
    {
        $variant = $this->variant(stock: 5);
        $order = $this->order($variant, quantity: 2);
        $payment = $this->startedPayment($order);

        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);

        $this->fakeValidation($payment);

        $this->post(route('api.v1.payments.sslcommerz.success'), [
            'tran_id' => $payment->tran_id,
            'val_id' => 'val-1',
            // The browser's own idea of what happened, which is worth nothing.
            'status' => 'VALID',
            'amount' => '1.00',
        ])->assertStatus(303)
            ->assertRedirectContains('status=paid');

        $order->refresh();

        $this->assertSame(OrderStatus::Confirmed, $order->status, 'A validated online payment confirms the order.');
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(PaymentState::Validated, $payment->refresh()->state);
        $this->assertSame('bank-1', $payment->bank_tran_id);
        $this->assertSame(3, $variant->refresh()->stock, 'The stock stays held.');
    }

    public function test_the_redirect_alone_confirms_nothing_when_the_gateway_disagrees(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);

        Http::fake([
            '*validationserverAPI*' => Http::response(['status' => 'INVALID_TRANSACTION', 'tran_id' => $payment->tran_id]),
        ]);

        $this->post(route('api.v1.payments.sslcommerz.success'), [
            'tran_id' => $payment->tran_id,
            'val_id' => 'val-1',
            'status' => 'VALID',
        ])->assertStatus(303)->assertRedirectContains('status=failed');

        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);
        $this->assertSame(PaymentStatus::Failed, $order->payment_status);
        $this->assertSame(PaymentState::Failed, $payment->refresh()->state);
    }

    public function test_a_payment_for_the_wrong_amount_is_refused(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);

        // The gateway says it took ten taka for an order of a thousand.
        $this->fakeValidation($payment, ['amount' => '10.00']);

        $this->post(route('api.v1.payments.sslcommerz.ipn'), [
            'tran_id' => $payment->tran_id,
            'val_id' => 'val-1',
        ])->assertOk();

        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);
        $this->assertSame(PaymentState::Failed, $payment->refresh()->state);
        $this->assertSame('The amount paid does not match the order total.', $payment->failure_reason);
    }

    public function test_an_answer_about_a_different_transaction_is_refused(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);

        $this->fakeValidation($payment, ['tran_id' => 'somebody-elses-order']);

        $this->post(route('api.v1.payments.sslcommerz.ipn'), ['tran_id' => $payment->tran_id, 'val_id' => 'val-1'])
            ->assertOk();

        $this->assertSame(PaymentState::Failed, $payment->refresh()->state);
        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);
    }

    public function test_the_ipn_and_the_redirect_racing_each_other_confirm_the_order_once(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);
        $this->fakeValidation($payment);

        $this->post(route('api.v1.payments.sslcommerz.ipn'), ['tran_id' => $payment->tran_id, 'val_id' => 'val-1'])->assertOk();
        $this->post(route('api.v1.payments.sslcommerz.success'), ['tran_id' => $payment->tran_id, 'val_id' => 'val-1'])->assertStatus(303);

        $order->refresh();

        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertCount(
            1,
            $order->history()->where('to_status', OrderStatus::Confirmed)->get(),
            'The order must be confirmed once, however many callbacks arrive.',
        );
    }

    public function test_money_arriving_after_the_order_expired_is_flagged_rather_than_taken(): void
    {
        $variant = $this->variant(stock: 4);
        $order = $this->order($variant, quantity: 2);
        $payment = $this->startedPayment($order);

        $this->assertSame(2, $variant->refresh()->stock);

        // Nobody paid in time, so the order was given up on and its stock went
        // back on the shelf.
        $this->travelTo(now()->addHour());
        $this->assertSame(0, Artisan::call('orders:expire-unpaid'));

        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(4, $variant->refresh()->stock);

        // And only then does the payment come through.
        $this->fakeValidation($payment);

        $this->post(route('api.v1.payments.sslcommerz.ipn'), ['tran_id' => $payment->tran_id, 'val_id' => 'val-1'])->assertOk();

        $this->assertSame(PaymentState::ValidatedAfterCancel, $payment->refresh()->state);
        $this->assertSame(OrderStatus::Cancelled, $order->refresh()->status, 'A late payment must not resurrect the order.');
        $this->assertSame(4, $variant->refresh()->stock, 'Nor take back stock that may since have been sold.');
        $this->assertDatabaseHas('activity_log', ['event' => 'payment_after_cancel']);
    }

    public function test_a_cancelled_payment_leaves_the_order_open_to_try_again(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);

        $this->post(route('api.v1.payments.sslcommerz.cancel'), ['tran_id' => $payment->tran_id])
            ->assertStatus(303)
            ->assertRedirectContains('status=cancelled');

        $this->assertSame(PaymentState::Cancelled, $payment->refresh()->state);
        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);

        // Trying again is a second attempt, not a second order.
        $this->fakeSession();

        $this->postJson(route('api.v1.orders.pay', $order->number), ['phone' => '01712345678'])
            ->assertOk()
            ->assertJsonPath('data.gateway_url', 'https://sandbox.sslcommerz.com/EasyCheckOut/testcde123');

        $this->assertCount(2, $order->payments()->get());
        $this->assertSame(1, Order::query()->count());
    }

    public function test_an_order_already_paid_for_cannot_be_paid_again(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);
        $this->fakeValidation($payment);

        $this->post(route('api.v1.payments.sslcommerz.ipn'), ['tran_id' => $payment->tran_id, 'val_id' => 'val-1'])->assertOk();

        $this->postJson(route('api.v1.orders.pay', $order->number), ['phone' => '01712345678'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_NOT_PAYABLE');
    }

    public function test_the_rest_of_a_partly_paid_order_cannot_be_paid_online(): void
    {
        $order = $this->order();
        app(OrderStatusService::class)->markPartiallyPaid($order, 10_000, note: 'Advance by bKash');
        $this->fakeSession();

        $this->postJson(route('api.v1.orders.pay', $order->number), ['phone' => '01712345678'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'PAYMENT_NOT_PAYABLE');

        Http::assertNothingSent();
        $this->assertSame(0, $order->payments()->count());
        $this->assertSame(PaymentStatus::PartiallyPaid, $order->refresh()->payment_status);
    }

    public function test_someone_elses_order_cannot_be_paid_for(): void
    {
        $order = $this->order();

        $this->postJson(route('api.v1.orders.pay', $order->number), ['phone' => '01812345678'])
            ->assertNotFound();

        $this->postJson(route('api.v1.orders.pay', $order->number), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
    }

    public function test_a_callback_for_an_unknown_transaction_changes_nothing(): void
    {
        $order = $this->order();
        Http::fake();

        $this->post(route('api.v1.payments.sslcommerz.success'), ['tran_id' => 'made-up', 'val_id' => 'val-1'])
            ->assertStatus(303)
            ->assertRedirectContains('status=unknown');

        $this->assertSame(OrderStatus::Pending, $order->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_a_gateway_that_will_not_open_a_session_does_not_lose_the_order(): void
    {
        Http::fake(['*gwprocess*' => Http::response(['status' => 'FAILED', 'failedreason' => 'Store is inactive'])]);

        $variant = $this->variant();

        $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => ['name' => 'Rafi Ahmed', 'phone' => '01712345678', 'line1' => 'House 12', 'district_id' => $this->district->id],
            'payment_method' => 'sslcommerz',
        ])
            ->assertCreated()
            // The order stands; the shopper is sent to /orders/{number}/pay.
            ->assertJsonPath('payment', null);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(PaymentState::Failed, Payment::query()->sole()->state);
    }

    public function test_the_online_method_is_not_offered_without_credentials(): void
    {
        config(['services.sslcommerz.store_id' => null]);

        $variant = $this->variant();

        $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => ['name' => 'Rafi Ahmed', 'phone' => '01712345678', 'line1' => 'House 12', 'district_id' => $this->district->id],
            'payment_method' => 'sslcommerz',
        ])->assertStatus(422)->assertJsonPath('code', 'PAYMENT_METHOD_UNAVAILABLE');
    }

    public function test_staff_can_refund_part_of_an_order_and_then_the_rest(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);
        $this->fakeValidation($payment);
        $this->post(route('api.v1.payments.sslcommerz.ipn'), ['tran_id' => $payment->tran_id, 'val_id' => 'val-1'])->assertOk();

        Http::fake([
            '*merchantTransIDvalidationAPI*' => Http::response([
                'APIConnect' => 'DONE',
                'status' => 'success',
                'refund_ref_id' => 'refund-1',
            ]),
        ]);

        $token = $this->tokenFor(User::factory()->withPermissions(
            PermissionName::OrdersView,
            PermissionName::OrdersRefund,
        )->create());

        $total = $order->refresh()->grand_total;

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.refunds.store', $order), ['amount' => 40_000, 'reason' => 'One item returned'])
            ->assertCreated()
            ->assertJsonPath('data.state', 'processing')
            ->assertJsonPath('meta.refundable', $total - 40_000);

        $this->assertSame(PaymentStatus::PartiallyRefunded, $order->refresh()->payment_status);

        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.admin.orders.refunds.store', $order), ['reason' => 'Rest of the order'])
            ->assertCreated()
            ->assertJsonPath('meta.refundable', 0);

        $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);

        // And nothing beyond that.
        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.admin.orders.refunds.store', $order), ['amount' => 100, 'reason' => 'Once more'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'REFUND_NOT_POSSIBLE');
    }

    public function test_an_order_paid_in_cash_cannot_be_refunded_through_the_gateway(): void
    {
        $order = $this->order();

        $token = $this->tokenFor(User::factory()->withPermissions(
            PermissionName::OrdersView,
            PermissionName::OrdersRefund,
        )->create());

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.refunds.store', $order), ['amount' => 1_000, 'reason' => 'Returned'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'REFUND_NOT_POSSIBLE');
    }

    public function test_refunding_needs_the_refund_permission(): void
    {
        $order = $this->order();
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView)->create());

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.refunds.store', $order), ['amount' => 1_000, 'reason' => 'Returned'])
            ->assertForbidden();

        $this->withToken($token)->getJson(route('api.v1.admin.orders.refunds.index', $order))->assertOk();
    }

    public function test_every_step_of_an_online_payment_is_logged(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);

        $this->post(route('api.v1.payments.sslcommerz.cancel'), ['tran_id' => $payment->tran_id])->assertStatus(303);

        $this->assertSame(PaymentStatus::Failed, $order->refresh()->payment_status);

        $events = Activity::query()->where('event', 'like', 'payment%')->orderBy('id')->pluck('event')->all();

        $this->assertSame(['payment_started', 'payment_cancelled', 'payment_status'], $events);

        $change = Activity::query()->where('event', 'payment_status')->sole();

        $this->assertSame('system', $change->log_name);
        $this->assertSame(
            ['old' => ['payment_status' => 'pending'], 'attributes' => ['payment_status' => 'failed']],
            $change->attribute_changes?->toArray(),
        );
    }

    public function test_a_refund_changing_the_payment_status_is_logged_and_so_is_its_outcome(): void
    {
        $order = $this->order();
        $payment = $this->startedPayment($order);
        $this->fakeValidation($payment);
        $this->post(route('api.v1.payments.sslcommerz.ipn'), ['tran_id' => $payment->tran_id, 'val_id' => 'val-1'])->assertOk();

        Http::fake([
            '*merchantTransIDvalidationAPI*' => Http::sequence()
                ->push(['APIConnect' => 'DONE', 'status' => 'success', 'refund_ref_id' => 'refund-1'])
                ->push(['APIConnect' => 'DONE', 'status' => 'refunded']),
        ]);

        $staff = User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersRefund)->create();

        $this->withToken($this->tokenFor($staff))
            ->postJson(route('api.v1.admin.orders.refunds.store', $order), ['reason' => 'Out of stock after all'])
            ->assertCreated();

        $change = Activity::query()->where('event', 'payment_status')->latest('id')->firstOrFail();

        $this->assertSame('admin', $change->log_name);
        $this->assertTrue($change->causer?->is($staff));
        $this->assertSame(
            ['old' => ['payment_status' => 'paid'], 'attributes' => ['payment_status' => 'refunded']],
            $change->attribute_changes?->toArray(),
        );

        Artisan::call('payments:poll-refunds');

        $this->assertSame(RefundState::Completed, Refund::query()->sole()->state);

        $outcome = Activity::query()->where('event', 'refund_completed')->sole();

        $this->assertSame('system', $outcome->log_name);
        $this->assertTrue($outcome->subject?->is($order));
    }
}
