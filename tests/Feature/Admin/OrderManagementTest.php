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
use App\Models\ProductVariant;
use App\Models\User;
use App\Notifications\OrderStatusNotification;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Orders\InvoiceRenderer;
use App\Services\Orders\OrderStatusService;
use App\Services\Settings\SettingsRepository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * Working through orders in the back office: who may move one on, where it may
 * go, and what happens to the stock when it stops.
 */
class OrderManagementTest extends ApiTestCase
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

    protected function order(?ProductVariant $variant = null, int $quantity = 1, PaymentMethod $method = PaymentMethod::CashOnDelivery): Order
    {
        $variant ??= $this->variant();

        return app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $variant, 'quantity' => $quantity]],
            customer: null,
            contactName: 'Rafi Ahmed',
            contactPhone: '+8801712345678',
            contactEmail: null,
            shippingAddress: ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12'],
            billingAddress: null,
            districtId: null,
            paymentMethod: $method,
            source: OrderSource::BuyNow,
        ));
    }

    protected function staff(PermissionName ...$permissions): string
    {
        return $this->tokenFor(User::factory()->withPermissions(...$permissions)->create());
    }

    public function test_staff_see_the_order_list_and_can_filter_it(): void
    {
        $this->order();
        $paid = $this->order();
        $paid->forceFill(['status' => OrderStatus::Confirmed, 'payment_status' => PaymentStatus::Paid])->save();

        $token = $this->staff(PermissionName::OrdersView);

        $this->withToken($token)->getJson(route('api.v1.admin.orders.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.item_count', 1);

        $this->withToken($token)->getJson(route('api.v1.admin.orders.index', ['status' => 'confirmed']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', $paid->number);

        $this->withToken($token)->getJson(route('api.v1.admin.orders.index', ['q' => '01712345678']))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->withToken($token)->getJson(route('api.v1.admin.orders.index', ['q' => 'nobody']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_an_order_moves_only_where_its_status_allows(): void
    {
        $order = $this->order();
        $token = $this->staff(
            PermissionName::OrdersView,
            PermissionName::OrdersUpdate,
            PermissionName::OrdersFulfil,
        );

        // Pending cannot jump straight to delivered.
        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'delivered'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_ORDER_TRANSITION');

        foreach (['confirmed', 'processing', 'packed', 'shipped', 'delivered'] as $step) {
            $this->withToken($token)
                ->postJson(route('api.v1.admin.orders.status', $order), ['status' => $step])
                ->assertOk()
                ->assertJsonPath('data.status', $step);
        }

        $order->refresh();

        $this->assertNotNull($order->confirmed_at);
        $this->assertNotNull($order->delivered_at);
        $this->assertCount(6, $order->history()->get(), 'Placing it and five moves.');
    }

    public function test_each_step_needs_its_own_permission(): void
    {
        $order = $this->order();

        // May confirm, but not cancel.
        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'cancelled'])
            ->assertForbidden();

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'confirmed'])
            ->assertOk();

        // Packing is a different job again.
        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'processing'])
            ->assertOk();

        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'packed'])
            ->assertForbidden();
    }

    public function test_cancelling_puts_the_stock_back_once(): void
    {
        $variant = $this->variant(stock: 10);
        $order = $this->order($variant, quantity: 3);

        $this->assertSame(7, $variant->refresh()->stock);

        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersCancel, PermissionName::OrdersRefund);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'cancelled', 'note' => 'Customer unreachable'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertSame(10, $variant->refresh()->stock);

        // Refunding a cancelled order must not hand the stock back twice.
        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'refunded'])
            ->assertOk();

        $this->assertSame(10, $variant->refresh()->stock);
    }

    public function test_marking_a_cash_order_paid_confirms_it(): void
    {
        $order = $this->order();
        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.payment', $order), ['note' => 'Cash received at the counter'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', PaymentStatus::Paid->value)
            ->assertJsonPath('data.status', OrderStatus::Confirmed->value);
    }

    public function test_the_order_detail_offers_only_the_steps_that_are_allowed(): void
    {
        $order = $this->order();

        $this->withToken($this->staff(PermissionName::OrdersView))
            ->getJson(route('api.v1.admin.orders.show', $order))
            ->assertOk()
            ->assertJsonPath('data.allowed_transitions.0.status', 'confirmed')
            ->assertJsonPath('data.allowed_transitions.0.permission', 'orders.update')
            ->assertJsonPath('data.allowed_transitions.1.status', 'on_hold')
            ->assertJsonPath('data.allowed_transitions.1.permission', 'orders.update')
            ->assertJsonPath('data.allowed_transitions.2.status', 'cancelled')
            ->assertJsonPath('data.allowed_transitions.2.permission', 'orders.cancel')
            ->assertJsonCount(3, 'data.allowed_transitions');
    }

    public function test_orders_need_their_permissions(): void
    {
        $order = $this->order();
        $token = $this->staff(PermissionName::ProductsView);

        $this->withToken($token)->getJson(route('api.v1.admin.orders.index'))->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.orders.show', $order))->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.orders.summary'))->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.orders.invoice', $order))->assertForbidden();
        $this->withToken($token)->postJson(route('api.v1.admin.orders.payment', $order), [])->assertForbidden();
    }

    public function test_the_back_office_can_download_an_invoice(): void
    {
        $order = $this->order();

        $response = $this->withToken($this->staff(PermissionName::OrdersView))
            ->get(route('api.v1.admin.orders.invoice', $order))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
    }

    public function test_unpaid_online_orders_are_cancelled_when_their_window_passes(): void
    {
        $variant = $this->variant(stock: 5);

        config(['services.sslcommerz.store_id' => 'testbox']);
        $online = $this->order($variant, quantity: 2, method: PaymentMethod::SslCommerz);
        $cash = $this->order($this->variant(), quantity: 1);

        $this->assertSame(3, $variant->refresh()->stock);
        $this->assertNotNull($online->payment_expires_at);

        $this->travelTo(now()->addHour());
        $this->assertSame(0, Artisan::call('orders:expire-unpaid'));

        $this->assertSame(OrderStatus::Cancelled, $online->refresh()->status);
        $this->assertSame(5, $variant->refresh()->stock, 'The stock goes back on the shelf.');

        // Cash orders are not waiting on a gateway, so they are left alone.
        $this->assertSame(OrderStatus::Pending, $cash->refresh()->status);
    }

    public function test_a_payment_recorded_by_mistake_can_be_taken_back_and_recorded_again(): void
    {
        $order = $this->order();
        $staff = User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersUpdate)->create();
        $token = $this->tokenFor($staff);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'paid'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', PaymentStatus::Paid->value);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'unpaid', 'note' => 'Marked on the wrong order'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', PaymentStatus::Unpaid->value)
            // Taking the payment back does not take the confirmation back.
            ->assertJsonPath('data.status', OrderStatus::Confirmed->value);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'paid'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', PaymentStatus::Paid->value);

        $entries = Activity::query()->where('event', 'payment_status')->orderBy('id')->get();

        $this->assertSame(
            [['unpaid', 'paid'], ['paid', 'unpaid'], ['unpaid', 'paid']],
            $entries->map(static fn (Activity $entry): array => [
                $entry->attribute_changes?->get('old')['payment_status'] ?? null,
                $entry->attribute_changes?->get('attributes')['payment_status'] ?? null,
            ])->all(),
        );
        $this->assertSame(['admin'], $entries->pluck('log_name')->unique()->values()->all());
        $this->assertTrue($entries->every(static fn (Activity $entry): bool => $entry->causer?->is($staff) === true));
        $this->assertSame('Marked on the wrong order', $entries->get(1)?->properties?->get('note'));
    }

    public function test_staff_may_change_the_payment_status_of_an_order_in_any_state(): void
    {
        $order = $this->order();
        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate, PermissionName::OrdersCancel);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'cancelled'])
            ->assertOk();

        // Cash collected for an order that was then cancelled is still cash.
        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.payment', $order), [])
            ->assertOk()
            ->assertJsonPath('data.payment_status', PaymentStatus::Paid->value)
            ->assertJsonPath('data.status', OrderStatus::Cancelled->value);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'unpaid'])
            ->assertOk()
            ->assertJsonPath('data.payment_status', PaymentStatus::Unpaid->value);
    }

    public function test_setting_the_payment_status_an_order_already_has_logs_nothing(): void
    {
        $order = $this->order();

        $this->withToken($this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate))
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'unpaid'])
            ->assertOk();

        $this->assertSame(0, Activity::query()->where('event', 'payment_status')->count());
    }

    public function test_only_paid_partially_paid_and_unpaid_can_be_set_by_hand(): void
    {
        $order = $this->order();

        $this->withToken($this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate))
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'refunded'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_status');

        $this->assertSame(PaymentStatus::Unpaid, $order->refresh()->payment_status);
    }

    public function test_a_partial_payment_records_the_amount_and_confirms_the_order(): void
    {
        $order = $this->order();
        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.payment', $order), [
                'payment_status' => 'partially_paid',
                'amount' => 30_000,
                'note' => 'Advance by bKash to confirm the order',
            ])
            ->assertOk()
            ->assertJsonPath('data.payment_status', PaymentStatus::PartiallyPaid->value)
            ->assertJsonPath('data.status', OrderStatus::Confirmed->value)
            ->assertJsonPath('data.totals.grand_total', 100_000)
            ->assertJsonPath('data.totals.amount_paid', 30_000)
            ->assertJsonPath('data.totals.amount_due', 70_000);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.orders.index', ['payment_status' => 'partially_paid']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount_paid', 30_000)
            ->assertJsonPath('data.0.amount_due', 70_000);

        $entry = Activity::query()->where('event', 'payment_status')->sole();
        $this->assertSame(
            ['old' => ['payment_status' => 'unpaid', 'amount_paid' => 0], 'attributes' => ['payment_status' => 'partially_paid', 'amount_paid' => 30_000]],
            $entry->attribute_changes?->toArray(),
        );
        $this->assertSame('Advance by bKash to confirm the order', $entry->properties?->get('note'));
    }

    public function test_a_partial_payment_can_be_raised_then_completed_or_taken_back(): void
    {
        $order = $this->order();
        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate);
        $pay = fn (array $body) => $this->withToken($token)->postJson(route('api.v1.admin.orders.payment', $order), $body)->assertOk();

        // The amount is everything received so far, not the latest instalment.
        $pay(['payment_status' => 'partially_paid', 'amount' => 30_000]);
        $pay(['payment_status' => 'partially_paid', 'amount' => 80_000])
            ->assertJsonPath('data.totals.amount_paid', 80_000)
            ->assertJsonPath('data.totals.amount_due', 20_000);

        $pay(['payment_status' => 'paid'])
            ->assertJsonPath('data.payment_status', PaymentStatus::Paid->value)
            ->assertJsonPath('data.totals.amount_paid', 100_000)
            ->assertJsonPath('data.totals.amount_due', 0);

        $pay(['payment_status' => 'unpaid'])
            ->assertJsonPath('data.payment_status', PaymentStatus::Unpaid->value)
            ->assertJsonPath('data.totals.amount_paid', 0)
            ->assertJsonPath('data.totals.amount_due', 100_000);

        // Each change is logged, the same amount sent twice only once.
        $pay(['payment_status' => 'partially_paid', 'amount' => 40_000]);
        $pay(['payment_status' => 'partially_paid', 'amount' => 40_000]);

        $this->assertSame(
            [[0, 30_000], [30_000, 80_000], [80_000, 100_000], [100_000, 0], [0, 40_000]],
            Activity::query()->where('event', 'payment_status')->orderBy('id')->get()->map(static fn (Activity $entry): array => [
                $entry->attribute_changes?->get('old')['amount_paid'] ?? null,
                $entry->attribute_changes?->get('attributes')['amount_paid'] ?? null,
            ])->all(),
        );
    }

    public function test_a_partial_payment_must_be_something_and_less_than_the_total(): void
    {
        $order = $this->order();
        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate);

        foreach ([null, 0, -500, 100_000, 150_000, 'abc', 500.5] as $amount) {
            $this->withToken($token)
                ->postJson(route('api.v1.admin.orders.payment', $order), array_filter(
                    ['payment_status' => 'partially_paid', 'amount' => $amount],
                    static fn (mixed $value): bool => $value !== null,
                ))
                ->assertUnprocessable()
                ->assertJsonValidationErrors('amount');
        }

        // The whole total is a full payment, and is told so.
        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'partially_paid', 'amount' => 100_000])
            ->assertJsonPath('errors.amount.0', 'A partial payment must be less than the order total. If all of it has been paid, mark the order paid.');

        // An amount means nothing alongside paid or unpaid, so it is refused rather than ignored.
        foreach ([[], ['payment_status' => 'paid'], ['payment_status' => 'unpaid']] as $body) {
            $this->withToken($token)
                ->postJson(route('api.v1.admin.orders.payment', $order), $body + ['amount' => 30_000])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('amount');
        }

        $order->refresh();
        $this->assertSame(PaymentStatus::Unpaid, $order->payment_status);
        $this->assertSame(0, $order->amount_paid);
        $this->assertSame(OrderStatus::Pending, $order->status);
    }

    public function test_the_customer_sees_what_is_paid_and_what_is_still_due(): void
    {
        $order = $this->order();

        $this->withToken($this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate))
            ->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'partially_paid', 'amount' => 25_000])
            ->assertOk();

        $this->asFreshRequest();

        $this->getJson(route('api.v1.orders.track', ['number' => $order->number, 'phone' => '01712345678']))
            ->assertOk()
            ->assertJsonPath('data.payment_status', PaymentStatus::PartiallyPaid->value)
            ->assertJsonPath('data.totals.amount_paid', 25_000)
            ->assertJsonPath('data.totals.amount_due', 75_000);
    }

    public function test_the_invoice_of_a_partly_paid_order_shows_what_is_paid_and_due(): void
    {
        $order = $this->order();
        app(OrderStatusService::class)->markPartiallyPaid($order, 25_000);

        $invoice = new class(app(SettingsRepository::class)) extends InvoiceRenderer
        {
            public function markup(Order $order): string
            {
                return $this->html($order);
            }
        };

        $html = $invoice->markup($order->refresh());

        $this->assertStringContainsString('Cash on delivery - Partially paid', $html);
        $this->assertStringContainsString('<td>Paid</td><td class="right">৳250</td>', $html);
        $this->assertStringContainsString('<td class="grand">Due</td><td class="grand right"><span class="sign">৳</span>750</td>', $html);
    }

    public function test_every_status_change_is_logged_with_who_made_it(): void
    {
        $order = $this->order();
        $staff = User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersUpdate)->create();

        $this->withToken($this->tokenFor($staff))
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'confirmed', 'note' => 'Phoned the customer'])
            ->assertOk();

        $activity = Activity::query()->where('event', 'order_status')->sole();

        $this->assertSame('admin', $activity->log_name);
        $this->assertTrue($activity->causer?->is($staff));
        $this->assertTrue($activity->subject?->is($order));
        $this->assertSame(
            ['old' => ['status' => 'pending'], 'attributes' => ['status' => 'confirmed']],
            $activity->attribute_changes?->toArray(),
        );
        $this->assertSame('Phoned the customer', $activity->properties?->get('note'));
    }

    /**
     * Places an order and sets where it has got to, as of a given day.
     */
    protected function placedOrder(string $placedAt, OrderStatus $status, PaymentStatus $payment): Order
    {
        $order = $this->order();
        $order->forceFill(['placed_at' => $placedAt, 'status' => $status, 'payment_status' => $payment])->save();

        return $order;
    }

    public function test_the_summary_counts_orders_by_step_and_payment_and_adds_up_the_sales(): void
    {
        $delivered = $this->placedOrder('2026-10-02 10:00:00', OrderStatus::Delivered, PaymentStatus::Paid);
        $processing = $this->placedOrder('2026-10-03 10:00:00', OrderStatus::Processing, PaymentStatus::Unpaid);
        $this->placedOrder('2026-10-04 10:00:00', OrderStatus::Cancelled, PaymentStatus::Unpaid);
        $this->placedOrder('2026-09-30 23:00:00', OrderStatus::Delivered, PaymentStatus::Paid);
        $this->placedOrder('2026-10-06 00:30:00', OrderStatus::Delivered, PaymentStatus::Paid);

        $sales = $delivered->grand_total + $processing->grand_total;

        $this->withToken($this->staff(PermissionName::OrdersView))
            ->getJson(route('api.v1.admin.orders.summary', ['from' => '2026-10-01', 'to' => '2026-10-05']))
            ->assertOk()
            ->assertJsonPath('data.range', ['from' => '2026-10-01', 'to' => '2026-10-05'])
            ->assertJsonPath('data.total_orders', 3)
            ->assertJsonPath('data.by_status.delivered', 1)
            ->assertJsonPath('data.by_status.processing', 1)
            ->assertJsonPath('data.by_status.cancelled', 1)
            ->assertJsonPath('data.by_status.pending', 0)
            ->assertJsonPath('data.by_payment_status.paid', 1)
            ->assertJsonPath('data.by_payment_status.unpaid', 2)
            ->assertJsonPath('data.by_payment_status.refunded', 0)
            ->assertJsonPath('data.by_payment_status.partially_paid', 0)
            ->assertJsonPath('data.sales', ['orders' => 2, 'amount' => $sales, 'average' => intdiv($sales, 2)]);
    }

    public function test_the_summary_without_dates_covers_all_time(): void
    {
        $this->placedOrder('2020-01-01 10:00:00', OrderStatus::Delivered, PaymentStatus::Paid);
        $this->order();

        $this->withToken($this->staff(PermissionName::OrdersView))
            ->getJson(route('api.v1.admin.orders.summary'))
            ->assertOk()
            ->assertJsonPath('data.range.from', null)
            ->assertJsonPath('data.total_orders', 2)
            ->assertJsonPath('data.by_status.pending', 1);
    }

    public function test_the_summary_with_no_orders_is_all_zeros_and_refuses_a_backwards_period(): void
    {
        $token = $this->staff(PermissionName::OrdersView);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.orders.summary', ['from' => '2026-10-01', 'to' => '2026-10-01']))
            ->assertOk()
            ->assertJsonPath('data.total_orders', 0)
            ->assertJsonPath('data.sales', ['orders' => 0, 'amount' => 0, 'average' => 0]);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.orders.summary', ['from' => '2026-10-05', 'to' => '2026-10-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');
    }

    /**
     * Moves an order along the given steps as staff who may do all of them.
     */
    protected function moveThrough(Order $order, string ...$steps): void
    {
        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate, PermissionName::OrdersFulfil, PermissionName::OrdersCancel);

        foreach ($steps as $step) {
            $this->asFreshRequest()->withToken($token)
                ->postJson(route('api.v1.admin.orders.status', $order), ['status' => $step])
                ->assertOk()
                ->assertJsonPath('data.status', $step);
        }
    }

    public function test_a_held_order_goes_back_to_the_step_it_was_held_at_and_no_further(): void
    {
        $order = $this->order();
        $this->moveThrough($order, 'confirmed', 'processing', 'on_hold');

        $token = $this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate, PermissionName::OrdersFulfil);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.orders.show', $order))
            ->assertOk()
            ->assertJsonPath('data.status', 'on_hold')
            ->assertJsonPath('data.allowed_transitions.0.status', 'processing')
            ->assertJsonPath('data.allowed_transitions.1.status', 'cancelled')
            ->assertJsonCount(2, 'data.allowed_transitions');

        // Hold is not a way round a step.
        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'packed'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_ORDER_TRANSITION')
            ->assertJsonPath('message', 'An order that is on_hold cannot become packed. It can only become: processing, cancelled.');

        $this->moveThrough($order, 'processing', 'packed', 'shipped');
    }

    public function test_an_order_can_be_held_only_before_it_ships(): void
    {
        $order = $this->order();
        $this->moveThrough($order, 'confirmed', 'processing', 'packed', 'shipped');

        $this->withToken($this->staff(PermissionName::OrdersView, PermissionName::OrdersUpdate))
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'on_hold'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INVALID_ORDER_TRANSITION');
    }

    public function test_coming_off_hold_keeps_the_confirmation_and_does_not_tell_the_customer_again(): void
    {
        $order = $this->order();
        $this->moveThrough($order, 'confirmed');
        $confirmedAt = $order->refresh()->confirmed_at;

        $this->travel(2)->hours();
        $this->moveThrough($order, 'on_hold', 'confirmed');

        $this->assertEquals($confirmedAt, $order->refresh()->confirmed_at);
        Notification::assertSentOnDemandTimes(OrderStatusNotification::class, 1);

        // A held order can still be cancelled, and that the customer is told.
        $this->moveThrough($order, 'on_hold', 'cancelled');
        $this->assertNotNull($order->refresh()->cancelled_at);
        Notification::assertSentOnDemandTimes(OrderStatusNotification::class, 2);
    }
}
