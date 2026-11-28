<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderSource;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Orders\BulkInvoiceRenderer;
use App\Services\Settings\SettingsRepository;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

/**
 * Printing many orders' invoices at once: one PDF, as many invoices to a page
 * as fit, and never one invoice torn across two pages.
 */
class BulkInvoiceTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function variant(): ProductVariant
    {
        $category = Category::factory()->create(['vat_rate_bp' => 0]);
        $variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => 100_000, 'stock' => 10])->save();

        return $variant->load('product');
    }

    protected function order(): Order
    {
        return app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $this->variant(), 'quantity' => 1]],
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
    }

    protected function staff(PermissionName ...$permissions): string
    {
        return $this->tokenFor(User::factory()->withPermissions(...$permissions)->create());
    }

    /**
     * An unsaved order with `$items` lines, for checking the layout without
     * placing dozens of real orders.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function orderWithItems(int $items, array $attributes = []): Order
    {
        static $sequence = 0;
        $sequence++;

        $lines = collect(range(1, $items))->map(static fn (int $line): OrderItem => (new OrderItem)->forceFill([
            'product_name' => $line % 2 === 0 ? 'অগ্নি নির্বাপক ৫ কেজি' : "Hex bolt M{$line}",
            'variant_label' => '5 kg',
            'sku' => "SKU-{$line}",
            'quantity' => 1,
            'unit_price' => 10_000,
            'vat_rate_bp' => 500,
            'vat_amount' => 500,
            'line_total' => 10_500,
        ]));

        return (new Order)->forceFill([
            'number' => sprintf('261129-T%04d', $sequence),
            'placed_at' => now(),
            'payment_method' => PaymentMethod::CashOnDelivery,
            'payment_status' => PaymentStatus::Unpaid,
            'shipping_address' => ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12', 'district' => 'Dhaka'],
            'billing_address' => null,
            'subtotal' => 10_000 * $items,
            'discount_total' => 0,
            'coupon_code' => null,
            'shipping_total' => 6_000,
            'shipping_vat' => 0,
            'grand_total' => 10_500 * $items + 6_000,
            'amount_paid' => 0,
            ...$attributes,
        ])->setRelation('items', $lines);
    }

    protected function pageCount(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page[^s]#', $pdf) ?: 0;
    }

    public function test_staff_download_several_orders_invoices_as_one_pdf(): void
    {
        $orders = [$this->order(), $this->order(), $this->order()];
        $ids = array_map(static fn (Order $order): int => $order->id, $orders);

        $response = $this->withToken($this->staff(PermissionName::OrdersView))
            ->post(route('api.v1.admin.orders.invoices'), ['ids' => $ids])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'attachment; filename="invoices-'.now()->format('Y-m-d').'-3-orders.pdf"');

        $pdf = (string) $response->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(1, $this->pageCount($pdf), 'Three one-item invoices share a page.');
    }

    public function test_the_ids_must_be_sent_as_an_array_in_the_body(): void
    {
        $first = $this->order();
        $second = $this->order();
        $token = $this->staff(PermissionName::OrdersView);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.invoices'), ['ids' => "{$first->id},{$second->id}"])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids' => 'Send the order ids as a list.']);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.orders.invoices', ['ids' => [$first->id, $second->id]]))
            ->assertStatus(405);
    }

    public function test_printing_invoices_needs_permission_to_see_orders(): void
    {
        $order = $this->order();

        $this->postJson(route('api.v1.admin.orders.invoices'), ['ids' => [$order->id]])->assertUnauthorized();

        $this->withToken($this->staff(PermissionName::ProductsView))
            ->postJson(route('api.v1.admin.orders.invoices'), ['ids' => [$order->id]])
            ->assertForbidden();
    }

    public function test_the_order_ids_are_checked_before_anything_is_printed(): void
    {
        $order = $this->order();
        $token = $this->staff(PermissionName::OrdersView);
        $print = fn (array $body) => $this->withToken($token)->postJson(route('api.v1.admin.orders.invoices'), $body);

        $print([])->assertUnprocessable()->assertJsonValidationErrors(['ids' => 'Select at least one order.']);
        $print(['ids' => []])->assertUnprocessable()->assertJsonValidationErrors('ids');
        $print(['ids' => [$order->id, 999999]])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids.1' => 'Order 999999 does not exist.']);
        $print(['ids' => [$order->id, 'abc']])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids.1' => 'Each order id must be a number.']);
        $print(['ids' => [$order->id, $order->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids.1' => 'An order is listed more than once.']);
        $print(['ids' => range(1, 101)])
            ->assertUnprocessable()->assertJsonValidationErrors(['ids' => 'Print at most 100 orders at a time.']);
    }

    public function test_invoices_follow_the_order_the_ids_were_sent_in(): void
    {
        $orders = collect([$this->order(), $this->order(), $this->order()])->reverse()->values();
        $renderer = app(BulkInvoiceRenderer::class);

        $this->withToken($this->staff(PermissionName::OrdersView))
            ->post(route('api.v1.admin.orders.invoices'), ['ids' => $orders->pluck('id')->all()])
            ->assertOk();

        $renderer->renderMany($orders->all());

        $this->assertSame($orders->pluck('number')->all(), array_keys($renderer->placements()));
    }

    public function test_small_invoices_are_stacked_several_to_a_page(): void
    {
        $renderer = app(BulkInvoiceRenderer::class);
        $orders = collect(range(1, 5))->map(fn (): Order => $this->orderWithItems(1))->all();

        $pdf = $renderer->renderMany($orders);

        $this->assertSame(1, $this->pageCount($pdf));
        $this->assertSame([1], array_values(array_unique(array_column($renderer->placements(), 'start'))));
    }

    public function test_an_invoice_that_does_not_fit_in_the_space_left_moves_whole_to_the_next_page(): void
    {
        $renderer = app(BulkInvoiceRenderer::class);
        $small = [$this->orderWithItems(1), $this->orderWithItems(1), $this->orderWithItems(1)];
        $large = $this->orderWithItems(30);

        $pdf = $renderer->renderMany([...$small, $large]);
        $placements = $renderer->placements();

        $this->assertSame(2, $this->pageCount($pdf));
        foreach ($small as $order) {
            $this->assertSame(['start' => 1, 'end' => 1], $placements[$order->number]);
        }
        $this->assertSame(['start' => 2, 'end' => 2], $placements[$large->number], 'Not split: all of it is on page 2.');
    }

    public function test_no_invoice_is_split_while_a_mix_of_sizes_is_packed(): void
    {
        $renderer = app(BulkInvoiceRenderer::class);
        $orders = array_map(fn (int $items): Order => $this->orderWithItems($items), [2, 9, 1, 14, 3, 22, 1, 6, 11, 1]);

        $renderer->renderMany($orders);

        $previousPage = 1;
        foreach ($renderer->placements() as $number => $placement) {
            $this->assertSame($placement['start'], $placement['end'], "Invoice {$number} is split across pages.");
            $this->assertGreaterThanOrEqual($previousPage, $placement['start']);
            $previousPage = $placement['start'];
        }
    }

    public function test_an_invoice_longer_than_a_page_starts_on_a_fresh_page_and_runs_on(): void
    {
        $renderer = app(BulkInvoiceRenderer::class);
        $small = $this->orderWithItems(1);
        $huge = $this->orderWithItems(80);
        $after = $this->orderWithItems(1);

        $renderer->renderMany([$small, $huge, $after]);
        $placements = $renderer->placements();

        $this->assertSame(1, $placements[$small->number]['start']);
        $this->assertSame(2, $placements[$huge->number]['start']);
        $this->assertGreaterThan(2, $placements[$huge->number]['end']);
        $this->assertSame($placements[$huge->number]['end'], $placements[$after->number]['start'], 'The next one carries on below it.');
    }

    public function test_the_compact_invoice_keeps_paid_and_due_and_repeats_no_address(): void
    {
        $renderer = new class(app(SettingsRepository::class)) extends BulkInvoiceRenderer
        {
            public function markup(Order $order): string
            {
                return $this->compactHtml($order);
            }
        };

        $partlyPaid = $this->orderWithItems(1, [
            'payment_status' => PaymentStatus::PartiallyPaid,
            'amount_paid' => 5_000,
            'billing_address' => ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12', 'district' => 'Dhaka'],
        ]);
        $html = $renderer->markup($partlyPaid);

        $this->assertStringContainsString('Cash on delivery - Partially paid', $html);
        $this->assertStringContainsString('<td>Paid</td><td class="right">৳50</td>', $html);
        $this->assertStringContainsString('<td class="grand">Due</td>', $html);
        $this->assertStringContainsString('<strong>Deliver to:</strong> Rafi Ahmed, +8801712345678, House 12, Dhaka', $html);
        $this->assertStringNotContainsString('Billed to', $html, 'Same address as the delivery: not repeated.');

        $billedElsewhere = $this->orderWithItems(1, [
            'billing_address' => ['name' => 'Acme Ltd', 'line1' => 'Office 4, Motijheel'],
        ]);

        $this->assertStringContainsString('<strong>Billed to:</strong> Acme Ltd, Office 4, Motijheel', $renderer->markup($billedElsewhere));
    }
}
