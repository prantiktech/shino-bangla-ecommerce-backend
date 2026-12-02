<?php

namespace Tests\Feature\Admin;

use App\Enums\ExportStatus;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReportExport;
use App\Models\User;
use App\Models\VisitorDay;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Orders\OrderStatusService;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\ApiTestCase;

/**
 * The dashboard, the reports and the activity log: the screens the owner runs
 * the shop from, and the figures behind them.
 */
class AnalyticsTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function variant(int $price = 100_000, int $stock = 50, ?int $cost = 60_000): ProductVariant
    {
        $category = Category::factory()->create(['vat_rate_bp' => 1500]);
        $variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => $price, 'stock' => $stock, 'cost_price' => $cost])->save();

        return $variant->load('product');
    }

    protected function order(?ProductVariant $variant = null, int $quantity = 1, ?User $customer = null, ?int $districtId = null): Order
    {
        $variant ??= $this->variant();

        return app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $variant, 'quantity' => $quantity]],
            customer: $customer,
            contactName: $customer->name ?? 'Rafi Ahmed',
            contactPhone: '+8801712345678',
            contactEmail: null,
            shippingAddress: ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12', 'district_id' => $districtId],
            billingAddress: null,
            districtId: $districtId,
            paymentMethod: PaymentMethod::CashOnDelivery,
            source: OrderSource::Cart,
        ));
    }

    protected function analyst(PermissionName ...$extra): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::DashboardView,
            PermissionName::ReportsView,
            ...$extra,
        )->create());
    }

    public function test_the_dashboard_counts_only_sales_that_stand(): void
    {
        $variant = $this->variant(100_000, stock: 50);

        $kept = $this->order($variant, quantity: 2);
        $lost = $this->order($variant, quantity: 1);

        app(OrderStatusService::class)->transition($lost, OrderStatus::Cancelled);

        $response = $this->withToken($this->analyst())
            ->getJson(route('api.v1.admin.dashboard'))
            ->assertOk();

        // 2 x 1,000 + 15% VAT = 2,300 taka gross, of which 300 is VAT.
        $this->assertSame(1, $response->json('data.totals.orders'));
        $this->assertSame(230_000, $response->json('data.totals.gross'));
        $this->assertSame(200_000, $response->json('data.totals.revenue'), 'Revenue is what the shop keeps: VAT is not its money.');
        $this->assertSame(30_000, $response->json('data.totals.vat'));

        $response->assertJsonPath('data.orders_by_status.cancelled', 1)
            ->assertJsonPath('data.needs_attention.pending_orders', 1);

        $this->assertNotNull($kept->number);
    }

    public function test_the_dashboard_lists_the_best_sellers_and_where_orders_go(): void
    {
        $this->seed(BangladeshLocationSeeder::class);
        $dhaka = Location::query()->where('level', 'district')->where('name', 'Dhaka')->value('id');
        $sylhet = Location::query()->where('level', 'district')->where('name', 'Sylhet')->value('id');
        $this->assertIsInt($dhaka);
        $this->assertIsInt($sylhet);

        $bestSeller = $this->variant();
        $other = $this->variant();

        $this->order($bestSeller, quantity: 3, districtId: $dhaka);
        $this->order($bestSeller, quantity: 2, districtId: $dhaka);
        $this->order($other, quantity: 1, districtId: $sylhet);
        app(OrderStatusService::class)->transition($this->order($other, quantity: 9, districtId: $sylhet), OrderStatus::Cancelled);
        $this->order($other, quantity: 1);

        $response = $this->withToken($this->analyst())
            ->getJson(route('api.v1.admin.dashboard', ['limit' => 5]))
            ->assertOk()
            ->assertJsonPath('data.top_products.0.product_id', $bestSeller->product_id)
            ->assertJsonPath('data.top_products.0.quantity', 5)
            ->assertJsonPath('data.top_products.0.slug', $bestSeller->product?->slug)
            ->assertJsonPath('data.top_products.1.quantity', 2)
            ->assertJsonPath('data.top_districts.0.name', 'Dhaka')
            ->assertJsonPath('data.top_districts.0.division', 'Dhaka')
            ->assertJsonPath('data.top_districts.0.orders', 2)
            ->assertJsonPath('data.top_districts.1.name', 'Sylhet')
            ->assertJsonPath('data.top_districts.1.orders', 1)
            ->assertJsonCount(2, 'data.top_districts');

        // The cancelled Sylhet order and the order with no district are left out.
        $this->assertEquals(66.7, $response->json('data.top_districts.0.share'));
        $this->assertSame($dhaka, Order::query()->latest('id')->skip(4)->firstOrFail()->district_id);

        $this->withToken($this->analyst())
            ->getJson(route('api.v1.admin.dashboard', ['limit' => 1]))
            ->assertJsonCount(1, 'data.top_products')
            ->assertJsonCount(1, 'data.top_districts');
    }

    public function test_orders_placed_before_the_district_column_get_it_from_their_address(): void
    {
        $this->seed(BangladeshLocationSeeder::class);
        $dhaka = Location::query()->where('level', 'district')->where('name', 'Dhaka')->value('id');
        $order = $this->order(districtId: is_int($dhaka) ? $dhaka : null);

        $migration = require database_path('migrations/2026_10_12_073748_add_district_to_orders.php');
        $migration->down();
        $migration->up();

        $this->assertSame($dhaka, $order->refresh()->district_id);
    }

    public function test_the_dashboard_chart_includes_the_quiet_days(): void
    {
        $this->order();

        $response = $this->withToken($this->analyst())
            ->getJson(route('api.v1.admin.dashboard', ['from' => now()->subDays(2)->toDateString(), 'to' => now()->toDateString()]))
            ->assertOk();

        $this->assertCount(3, $response->json('data.chart'), 'Every day in the range appears, busy or not.');
        $this->assertSame(1, $response->json('data.chart.2.orders'));
        $this->assertSame(0, $response->json('data.chart.0.orders'));
    }

    public function test_visitors_are_counted_once_a_day_without_storing_who_they_are(): void
    {
        $variant = $this->variant();
        $slug = $variant->product?->slug;

        // The same visitor, three times.
        for ($i = 0; $i < 3; $i++) {
            $this->postJson(route('api.v1.track.view'), ['product_slug' => $slug])->assertNoContent();
        }

        $this->assertSame(1, VisitorDay::query()->count(), 'One visitor, however many pages they open.');

        $row = VisitorDay::query()->sole();

        $this->assertSame(3, $row->views);
        $this->assertSame(64, strlen($row->visitor_hash), 'Stored as a hash, never an address.');
        $this->assertDatabaseHas('product_view_days', ['product_id' => $variant->product_id, 'views' => 3]);

        $this->withToken($this->analyst())
            ->getJson(route('api.v1.admin.dashboard'))
            ->assertOk()
            ->assertJsonPath('data.totals.visitors', 1)
            ->assertJsonPath('data.most_viewed.0.views', 3);
    }

    public function test_the_sales_report_adds_up_and_excludes_lost_orders(): void
    {
        $variant = $this->variant(100_000, stock: 50);

        $this->order($variant, quantity: 2);
        $cancelled = $this->order($variant, quantity: 5);
        app(OrderStatusService::class)->transition($cancelled, OrderStatus::Cancelled);

        $response = $this->withToken($this->analyst())
            ->getJson(route('api.v1.admin.reports.show', 'sales'))
            ->assertOk()
            ->assertJsonPath('data.type', 'sales');

        $this->assertSame(1, $response->json('data.totals.orders'));
        $this->assertSame(200_000, $response->json('data.totals.subtotal'));
        $this->assertSame(30_000, $response->json('data.totals.vat'));
        $this->assertSame(200_000, $response->json('data.totals.revenue'));
    }

    public function test_the_order_report_shows_what_each_order_has_paid_and_still_owes(): void
    {
        $variant = $this->variant(100_000, stock: 20);
        $statuses = app(OrderStatusService::class);

        $partly = $this->order($variant, quantity: 1);
        $statuses->markPartiallyPaid($partly, 40_000);
        $paid = $this->order($variant, quantity: 1);
        $statuses->markPaid($paid);
        $unpaid = $this->order($variant, quantity: 1);

        $response = $this->withToken($this->analyst())
            ->getJson(route('api.v1.admin.reports.show', 'order'))
            ->assertOk();

        $this->assertSame(
            [['key' => 'amount_paid', 'label' => 'Paid', 'type' => 'money'], ['key' => 'amount_due', 'label' => 'Due', 'type' => 'money']],
            array_slice($response->json('data.columns'), -2),
        );

        $rows = $response->collect('data.rows')->keyBy('number');
        $total = $partly->refresh()->grand_total;

        $this->assertSame(
            ['partially_paid', 40_000, $total - 40_000],
            [$rows[$partly->number]['payment_status'], $rows[$partly->number]['amount_paid'], $rows[$partly->number]['amount_due']],
        );
        $this->assertSame([$total, 0], [$rows[$paid->number]['amount_paid'], $rows[$paid->number]['amount_due']]);
        $this->assertSame([0, $total], [$rows[$unpaid->number]['amount_paid'], $rows[$unpaid->number]['amount_due']]);

        $this->assertSame(40_000 + $total, $response->json('data.totals.amount_paid'));
        $this->assertSame(($total - 40_000) + $total, $response->json('data.totals.amount_due'));
    }

    public function test_the_tax_report_equals_the_vat_the_orders_recorded(): void
    {
        $fifteen = $this->variant(100_000, stock: 20);
        $exempt = $this->variant(50_000, stock: 20, cost: 20_000);
        $exempt->product?->category?->forceFill(['vat_rate_bp' => 0])->save();

        $this->order($fifteen, quantity: 1);
        $this->order($exempt, quantity: 2);

        $response = $this->withToken($this->analyst())
            ->getJson(route('api.v1.admin.reports.show', 'tax'))
            ->assertOk();

        $collected = (int) Order::query()->sum('vat_total');

        $this->assertSame($collected, $response->json('data.totals.vat'));
        $this->assertSame(15_000, $response->json('data.totals.vat'), '15% of 1,000 taka and nothing on the exempt lines.');
    }

    public function test_a_report_keeps_the_prices_the_orders_were_placed_at(): void
    {
        $variant = $this->variant(100_000, stock: 20);
        $this->order($variant, quantity: 1);

        // The shop puts its prices up afterwards.
        $variant->forceFill(['price' => 500_000, 'cost_price' => 400_000])->save();

        $this->withToken($this->analyst(PermissionName::ProfitView))
            ->getJson(route('api.v1.admin.reports.show', 'product'))
            ->assertOk()
            ->assertJsonPath('data.totals.revenue', 100_000)
            ->assertJsonPath('data.totals.cost', 60_000)
            ->assertJsonPath('data.totals.margin', 40_000);
    }

    public function test_a_report_can_be_taken_away_as_a_file(): void
    {
        $this->order();

        $token = $this->analyst(PermissionName::ReportsExport);

        $id = $this->withToken($token)
            ->postJson(route('api.v1.admin.reports.exports.store', 'sales'), ['format' => 'csv'])
            ->assertAccepted()
            ->json('data.id');

        $export = ReportExport::query()->whereKey($id)->sole();

        $this->assertSame(ExportStatus::Ready, $export->status, 'The queue runs inline in tests.');
        $this->assertSame(1, $export->row_count);
        $this->assertTrue(Storage::disk('local')->exists((string) $export->path));
        $this->assertNotNull($export->expires_at);

        $response = $this->asFreshRequest()->withToken($token)
            ->get(route('api.v1.admin.reports.exports.download', $id))
            ->assertOk();

        $this->assertStringContainsString('Orders', $response->streamedContent());

        // Once expired the file is gone, and so is the row.
        $export->forceFill(['expires_at' => now()->subDay()])->save();

        $this->asFreshRequest()->withToken($token)
            ->get(route('api.v1.admin.reports.exports.download', $id))
            ->assertNotFound();

        $this->assertSame(0, Artisan::call('reports:prune-exports'));

        $this->assertFalse(Storage::disk('local')->exists((string) $export->path));
        $this->assertSame(0, ReportExport::query()->count());
    }

    public function test_profit_columns_are_shown_only_to_staff_who_may_see_profit(): void
    {
        $this->order($this->variant(100_000, cost: 60_000));

        foreach (['product', 'revenue'] as $type) {
            $report = $this->asFreshRequest()->withToken($this->analyst())
                ->getJson(route('api.v1.admin.reports.show', $type))
                ->assertOk()
                ->assertJsonPath('data.totals.cost', 60_000)
                ->assertJsonMissingPath('data.totals.margin')
                ->assertJsonMissingPath('data.rows.0.margin')
                ->json('data.columns');

            $this->assertNotContains('margin', array_column($report, 'key'), "The {$type} report hides its margin column.");
            $this->assertContains('cost', array_column($report, 'key'), "The {$type} report still shows cost.");

            $this->asFreshRequest()->withToken($this->analyst(PermissionName::ProfitView))
                ->getJson(route('api.v1.admin.reports.show', $type))
                ->assertOk()
                ->assertJsonPath('data.totals.margin', 40_000)
                ->assertJsonPath('data.rows.0.margin', 40_000);
        }
    }

    public function test_a_file_with_profit_is_kept_from_staff_who_may_not_see_profit(): void
    {
        $this->order($this->variant(100_000, cost: 60_000));

        $owner = $this->analyst(PermissionName::ReportsExport, PermissionName::ProfitView);
        $clerk = $this->analyst(PermissionName::ReportsExport);

        $withProfit = $this->withToken($owner)
            ->postJson(route('api.v1.admin.reports.exports.store', 'product'), ['format' => 'csv'])
            ->assertAccepted()
            ->json('data.id');
        $sales = $this->asFreshRequest()->withToken($owner)
            ->postJson(route('api.v1.admin.reports.exports.store', 'sales'), ['format' => 'csv'])
            ->json('data.id');

        $this->assertStringContainsString('Margin', $this->asFreshRequest()->withToken($owner)
            ->get(route('api.v1.admin.reports.exports.download', $withProfit))
            ->assertOk()
            ->streamedContent());

        // The clerk can neither see nor fetch the owner's file with profit in it.
        $listed = $this->asFreshRequest()->withToken($clerk)
            ->getJson(route('api.v1.admin.reports.exports.index'))
            ->assertOk()
            ->json('data.*.id');
        $this->assertSame([$sales], $listed);

        $this->asFreshRequest()->withToken($clerk)
            ->get(route('api.v1.admin.reports.exports.download', $withProfit))
            ->assertForbidden();

        // The clerk's own copy of the same report leaves the margin out, and
        // is no secret from anyone.
        $withoutProfit = $this->asFreshRequest()->withToken($clerk)
            ->postJson(route('api.v1.admin.reports.exports.store', 'product'), ['format' => 'csv'])
            ->json('data.id');

        $content = $this->asFreshRequest()->withToken($clerk)
            ->get(route('api.v1.admin.reports.exports.download', $withoutProfit))
            ->assertOk()
            ->streamedContent();
        $this->assertStringNotContainsString('Margin', $content);
        $this->assertStringContainsString('Cost', $content);
    }

    public function test_exporting_is_a_separate_permission_from_reading(): void
    {
        $token = $this->analyst();

        $this->withToken($token)->getJson(route('api.v1.admin.reports.show', 'sales'))->assertOk();
        $this->withToken($token)->postJson(route('api.v1.admin.reports.exports.store', 'sales'))->assertForbidden();
    }

    public function test_the_activity_log_records_what_changed_and_who_changed_it(): void
    {
        $order = $this->order();

        $manager = User::factory()->withPermissions(
            PermissionName::OrdersView,
            PermissionName::OrdersUpdate,
            PermissionName::ActivityLogView,
        )->create();

        $token = $this->tokenFor($manager);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'confirmed'])
            ->assertOk();

        $response = $this->asFreshRequest()->withToken($token)
            ->getJson(route('api.v1.admin.activity-log.index', ['log' => 'admin']))
            ->assertOk();

        /** @var list<array<string, mixed>> $entries */
        $entries = $response->json('data');
        $entry = null;

        foreach ($entries as $candidate) {
            if (($candidate['event'] ?? null) === 'order_status') {
                $entry = $candidate;

                break;
            }
        }

        $this->assertNotNull($entry);
        $this->assertSame('pending', $entry['changes']['old']['status']);
        $this->assertSame('confirmed', $entry['changes']['new']['status']);
        $this->assertSame($manager->name, $entry['causer']['name']);

        // And the same entry can be found from the order itself.
        $this->asFreshRequest()->withToken($token)
            ->getJson(route('api.v1.admin.activity-log.subject', ['type' => $order->getMorphClass(), 'id' => $order->id]))
            ->assertOk()
            ->assertJsonPath('data.0.event', 'order_status');
    }

    public function test_the_activity_log_needs_its_own_permission(): void
    {
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView)->create());

        $this->withToken($token)->getJson(route('api.v1.admin.activity-log.index'))->assertForbidden();
    }

    public function test_the_customer_list_shows_what_each_has_spent(): void
    {
        $variant = $this->variant(100_000, stock: 50);

        $spender = User::factory()->customer()->withPhone('+8801712345678')->create();
        $quiet = User::factory()->customer()->withPhone('+8801812345678')->create();

        $this->order($variant, quantity: 2, customer: $spender);
        $this->order($variant, quantity: 1, customer: $spender);

        $token = $this->tokenFor(User::factory()->withPermissions(
            PermissionName::CustomersView,
            PermissionName::CustomersUpdate,
        )->create());

        $response = $this->withToken($token)
            ->getJson(route('api.v1.admin.customers.index', ['sort' => 'spent']))
            ->assertOk();

        $top = $response->json('data.0');

        $this->assertSame($spender->id, $top['id']);
        $this->assertSame(2, $top['orders_count']);
        $this->assertSame(345_000, $top['spent'], 'Three units plus VAT.');

        // Staff never appear in the customer list.
        $ids = array_column($response->json('data'), 'id');
        $this->assertContains($quiet->id, $ids);
        $this->assertCount(2, $ids);

        // Deactivating a customer takes their tokens away at once.
        $customerToken = $this->tokenFor($spender);

        $this->asFreshRequest()->withToken($token)
            ->putJson(route('api.v1.admin.customers.update', $spender), ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->asFreshRequest()->withToken($customerToken)
            ->getJson(route('api.v1.me.show'))
            ->assertUnauthorized();
    }

    public function test_staff_accounts_are_not_customers(): void
    {
        $staff = User::factory()->withPermissions(PermissionName::ProductsView)->create();

        $token = $this->tokenFor(User::factory()->withPermissions(
            PermissionName::CustomersView,
            PermissionName::CustomersUpdate,
        )->create());

        $this->withToken($token)
            ->getJson(route('api.v1.admin.customers.index'))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withToken($token)
            ->putJson(route('api.v1.admin.customers.update', $staff), ['name' => 'Renamed'])
            ->assertNotFound();
    }
}
