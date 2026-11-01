<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;

/**
 * The accounting page's figures, checked against a month worked out by hand.
 *
 * October 2026, counted on delivery:
 *
 *  - A, delivered 5 Oct, cash: 2 x ৳500 (cost ৳300 each), ৳100 discount,
 *    ৳135 VAT, ৳60 delivery, courier charged ৳60. Paid in full.
 *  - B, delivered 20 Oct, online: 1 x ৳500 with no cost price recorded,
 *    ৳50 refunded.
 *  - C, placed 25 Oct and still with the courier, unpaid: ৳200 (cost ৳120).
 *    A sale only when counting by the day ordered.
 *  - D, delivered 10 Oct then returned: never a sale.
 *  - E, delivered 28 Sep: the previous period.
 *
 * Expenses: ৳300 rent on 1 Oct, ৳50 marketing on 15 Oct, a deleted ৳999.99
 * on 15 Oct, and ৳10 on 15 Sep.
 */
class AccountingTest extends ApiTestCase
{
    protected string $token;

    protected Product $extinguisher;

    protected Product $blanket;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 10:00:00');

        $this->token = $this->tokenFor(User::factory()->withPermissions(PermissionName::AccountingView)->create());

        $safety = Category::factory()->create(['name' => 'Fire safety']);
        $this->extinguisher = Product::factory()->create(['name' => 'CO2 Extinguisher', 'category_id' => $safety->id]);
        $this->blanket = Product::factory()->create(['name' => 'Fire Blanket', 'category_id' => Category::factory()->create(['name' => 'Blankets'])->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{product: Product, quantity: int, unit_price: int, unit_cost: int|null, vat: int}>  $lines
     */
    protected function order(array $attributes, array $lines): Order
    {
        $order = new Order;
        $order->forceFill($attributes + [
            'number' => 'T-'.fake()->unique()->numerify('######'),
            'contact_name' => 'Rafi Ahmed',
            'contact_phone' => '+8801712345678',
            'status' => OrderStatus::Delivered->value,
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'source' => 'cart',
            'shipping_address' => ['line1' => 'House 12'],
            'discount_total' => 0,
            'vat_total' => 0,
            'shipping_total' => 0,
            'amount_paid' => 0,
        ])->save();

        foreach ($lines as $line) {
            $net = $line['unit_price'] * $line['quantity'] - (int) ($attributes['discount_total'] ?? 0);

            $order->items()->save(new OrderItem([
                'product_id' => $line['product']->id,
                'product_name' => $line['product']->name,
                'sku' => 'SKU-'.$line['product']->id,
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'unit_cost' => $line['unit_cost'],
                'price_source' => 'base',
                'discount_amount' => 0,
                'vat_rate_bp' => 0,
                'vat_amount' => $line['vat'],
                'line_total' => $net + $line['vat'],
            ]));
        }

        return $order;
    }

    protected function month(): void
    {
        $a = $this->order([
            'placed_at' => '2026-10-03 09:00:00', 'delivered_at' => '2026-10-05 15:00:00',
            'subtotal' => 100_000, 'discount_total' => 10_000, 'vat_total' => 13_500, 'shipping_total' => 6_000,
            'grand_total' => 109_500, 'amount_paid' => 109_500, 'payment_status' => 'paid',
        ], [['product' => $this->extinguisher, 'quantity' => 2, 'unit_price' => 50_000, 'unit_cost' => 30_000, 'vat' => 13_500]]);

        DB::table('shipments')->insert([
            'order_id' => $a->id, 'courier' => 'steadfast', 'consignment_id' => 'C-1', 'state' => 'delivered',
            'cod_amount' => 0, 'weight_grams' => 1000, 'delivery_charge' => 6_000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $b = $this->order([
            'placed_at' => '2026-10-18 09:00:00', 'delivered_at' => '2026-10-20 15:00:00', 'source' => 'buy_now',
            'payment_method' => 'sslcommerz', 'payment_status' => 'partially_refunded',
            'subtotal' => 50_000, 'grand_total' => 50_000, 'amount_paid' => 50_000,
        ], [['product' => $this->blanket, 'quantity' => 1, 'unit_price' => 50_000, 'unit_cost' => null, 'vat' => 0]]);

        DB::table('refunds')->insert([
            'order_id' => $b->id, 'amount' => 5_000, 'state' => 'completed', 'reason' => 'Dented',
            'completed_at' => '2026-10-21 12:00:00', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->order([
            'placed_at' => '2026-10-25 09:00:00', 'status' => OrderStatus::Shipped->value,
            'subtotal' => 20_000, 'grand_total' => 20_000,
        ], [['product' => $this->extinguisher, 'quantity' => 1, 'unit_price' => 20_000, 'unit_cost' => 12_000, 'vat' => 0]]);

        $this->order([
            'placed_at' => '2026-10-08 09:00:00', 'delivered_at' => '2026-10-10 15:00:00', 'status' => OrderStatus::Returned->value,
            'subtotal' => 70_000, 'grand_total' => 70_000,
        ], [['product' => $this->extinguisher, 'quantity' => 1, 'unit_price' => 70_000, 'unit_cost' => 40_000, 'vat' => 0]]);

        $this->order([
            'placed_at' => '2026-09-26 09:00:00', 'delivered_at' => '2026-09-28 15:00:00',
            'subtotal' => 40_000, 'grand_total' => 40_000, 'amount_paid' => 40_000, 'payment_status' => 'paid',
        ], [['product' => $this->extinguisher, 'quantity' => 1, 'unit_price' => 40_000, 'unit_cost' => 20_000, 'vat' => 0]]);

        $rent = ExpenseCategory::query()->where('name', 'Rent')->sole();
        $marketing = ExpenseCategory::query()->where('name', 'Marketing')->sole();

        $expense = static fn (ExpenseCategory $category, int $amount, string $on): Expense => Expense::query()->create([
            'expense_category_id' => $category->id, 'amount' => $amount, 'spent_on' => $on, 'description' => 'Test',
        ]);

        $expense($rent, 30_000, '2026-10-01');
        $expense($marketing, 5_000, '2026-10-15');
        $expense($marketing, 99_999, '2026-10-15')->delete();
        $expense($rent, 1_000, '2026-09-15');
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<JsonResponse>
     */
    protected function accounting(string $endpoint, array $query = []): TestResponse
    {
        return $this->withToken($this->token)->getJson(route("api.v1.admin.accounting.{$endpoint}", $query));
    }

    protected const array OCTOBER = ['from' => '2026-10-01', 'to' => '2026-10-31'];

    public function test_the_summary_adds_up_a_month_counted_on_delivery(): void
    {
        $this->month();

        $figures = $this->accounting('summary', self::OCTOBER)->assertOk()->json('data.figures');
        $value = static fn (string $key): mixed => $figures[$key]['value'];

        $this->assertSame(2, $value('orders'), 'Not yet delivered, returned and last month are not October sales.');
        $this->assertSame(3, $value('items_sold'));
        $this->assertSame(150_000, $value('gross_sales'));
        $this->assertSame(10_000, $value('discounts'));
        $this->assertSame(140_000, $value('net_sales'));
        $this->assertSame(6_000, $value('delivery_income'));
        $this->assertSame(5_000, $value('refunds'));
        $this->assertSame(141_000, $value('revenue'));
        $this->assertSame(13_500, $value('vat_collected'), 'Collected, but never revenue.');
        $this->assertSame(159_500, $value('customers_paid'));
        $this->assertSame(60_000, $value('cost_of_goods'));
        $this->assertSame(81_000, $value('gross_profit'));
        $this->assertSame(57.4, $value('gross_margin_percent'));
        $this->assertSame(6_000, $value('courier_charges'));
        $this->assertSame(35_000, $value('expenses'), 'A deleted expense is not spent money.');
        $this->assertSame(41_000, $value('operating_costs'));
        $this->assertSame(40_000, $value('net_profit'));
        $this->assertSame(28.4, $value('net_margin_percent'));
        $this->assertSame(79_750, $value('average_order_value'));
        $this->assertSame(40_500, $value('average_profit_per_order'));
        $this->assertSame(20_000, $value('average_net_profit_per_order'));
    }

    public function test_each_figure_is_compared_with_the_period_before(): void
    {
        $this->month();

        $this->accounting('summary', self::OCTOBER)
            ->assertOk()
            ->assertJsonPath('data.period', ['from' => '2026-10-01', 'to' => '2026-10-31', 'days' => 31, 'basis' => 'delivered', 'preset' => null])
            ->assertJsonPath('data.previous_period.from', '2026-08-31')
            ->assertJsonPath('data.previous_period.to', '2026-09-30')
            ->assertJsonPath('data.figures.revenue', ['value' => 141_000, 'previous' => 40_000, 'change' => 101_000, 'change_percent' => 252.5])
            ->assertJsonPath('data.figures.net_profit.previous', 19_000)
            // A margin's change is in points, not a percentage of a percentage.
            ->assertJsonPath('data.figures.gross_margin_percent.previous', 50)
            ->assertJsonPath('data.figures.gross_margin_percent.change', 7.4)
            ->assertJsonPath('data.figures.net_margin_percent.change', -19.1)
            ->assertJsonPath('data.figures.gross_margin_percent.change_percent', null);
    }

    public function test_it_says_how_much_of_the_sales_had_no_cost_price(): void
    {
        $this->month();

        $this->accounting('summary', self::OCTOBER)
            ->assertOk()
            ->assertJsonPath('data.missing_costs', ['lines' => 1, 'sales' => 50_000, 'share_percent' => 35.7]);
    }

    public function test_counting_by_the_day_ordered_includes_what_is_still_on_its_way(): void
    {
        $this->month();

        $this->accounting('summary', self::OCTOBER + ['basis' => 'placed'])
            ->assertOk()
            ->assertJsonPath('data.figures.orders.value', 3)
            ->assertJsonPath('data.figures.revenue.value', 161_000)
            ->assertJsonPath('data.figures.cost_of_goods.value', 72_000);
    }

    public function test_presets_work_out_their_own_dates(): void
    {
        $this->accounting('summary', ['preset' => 'this_month'])
            ->assertOk()
            ->assertJsonPath('data.period.from', '2026-11-01')
            ->assertJsonPath('data.period.to', '2026-11-01')
            ->assertJsonPath('data.period.preset', 'this_month');

        $this->accounting('summary', ['preset' => 'last_month'])
            ->assertOk()
            ->assertJsonPath('data.period.from', '2026-10-01')
            ->assertJsonPath('data.period.to', '2026-10-31')
            ->assertJsonPath('data.previous_period.from', '2026-09-01')
            ->assertJsonPath('data.previous_period.to', '2026-09-30');

        // This month so far is compared with the same days of last month.
        Carbon::setTestNow('2026-11-15 10:00:00');

        $this->accounting('summary', ['preset' => 'this_month'])
            ->assertOk()
            ->assertJsonPath('data.previous_period.from', '2026-10-01')
            ->assertJsonPath('data.previous_period.to', '2026-10-15');

        $this->accounting('summary', ['preset' => 'this_year'])
            ->assertOk()
            ->assertJsonPath('data.period.from', '2026-01-01')
            ->assertJsonPath('data.previous_period.from', '2025-01-01')
            ->assertJsonPath('data.previous_period.to', '2025-11-15');

        Carbon::setTestNow('2026-11-01 10:00:00');

        // 1 November 2026 is a Sunday; the week began on Saturday.
        $this->accounting('summary', ['preset' => 'this_week'])
            ->assertOk()
            ->assertJsonPath('data.period.from', '2026-10-31');

        $this->accounting('summary', ['preset' => 'all_time'])
            ->assertOk()
            ->assertJsonPath('data.previous_period', null);
    }

    public function test_the_timeline_buckets_by_week_and_adds_up_to_the_summary(): void
    {
        $this->month();

        $response = $this->accounting('timeline', self::OCTOBER + ['group' => 'week'])->assertOk();

        $this->assertSame(
            ['2026-09-26', '2026-10-03', '2026-10-10', '2026-10-17', '2026-10-24', '2026-10-31'],
            array_column($response->json('data.points'), 'period'),
        );

        $response
            // The first week is cut to the period.
            ->assertJsonPath('data.points.0.from', '2026-10-01')
            ->assertJsonPath('data.points.0.expenses', 30_000)
            ->assertJsonPath('data.points.1.revenue', 96_000)
            ->assertJsonPath('data.points.1.cost_of_goods', 60_000)
            ->assertJsonPath('data.points.1.courier_charges', 6_000)
            ->assertJsonPath('data.points.3.revenue', 45_000)
            ->assertJsonPath('data.points.4.orders', 0)
            ->assertJsonPath('data.totals.revenue', 141_000)
            ->assertJsonPath('data.totals.net_profit', 40_000);
    }

    public function test_the_timeline_chooses_a_grouping_and_refuses_an_unreadable_one(): void
    {
        $this->accounting('timeline', self::OCTOBER)->assertOk()->assertJsonPath('data.group', 'day')->assertJsonCount(31, 'data.points');
        $this->accounting('timeline', ['from' => '2026-01-01', 'to' => '2026-10-31'])->assertOk()->assertJsonPath('data.group', 'week');
        $this->accounting('timeline', ['from' => '2024-01-01', 'to' => '2026-10-31', 'group' => 'month'])->assertOk()->assertJsonCount(34, 'data.points');

        $this->accounting('timeline', ['from' => '2024-01-01', 'to' => '2026-10-31', 'group' => 'day'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('group');

        $this->accounting('timeline', ['from' => '2026-10-31', 'to' => '2026-10-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('from');
    }

    public function test_the_breakdown_by_product_ranks_and_rolls_up_the_rest(): void
    {
        $this->month();

        $this->accounting('breakdown', self::OCTOBER + ['by' => 'product', 'sort' => 'profit', 'limit' => 1])
            ->assertOk()
            ->assertJsonPath('data.measure', 'goods_sales')
            ->assertJsonPath('data.rows.0.label', 'Fire Blanket')
            ->assertJsonPath('data.rows.0.profit', 50_000)
            ->assertJsonPath('data.rows.0.share_percent', 35.7)
            ->assertJsonPath('data.others.rows', 1)
            ->assertJsonPath('data.others.sales', 90_000)
            ->assertJsonPath('data.others.profit', 30_000)
            ->assertJsonPath('data.totals', ['orders' => 2, 'quantity' => 3, 'sales' => 140_000, 'cost' => 60_000, 'profit' => 80_000]);
    }

    public function test_the_breakdown_by_payment_method_adds_up_to_revenue(): void
    {
        $this->month();

        $this->accounting('breakdown', self::OCTOBER + ['by' => 'payment_method'])
            ->assertOk()
            ->assertJsonPath('data.measure', 'revenue')
            ->assertJsonPath('data.rows.0.label', 'Cash on delivery')
            ->assertJsonPath('data.rows.0.sales', 96_000)
            ->assertJsonPath('data.rows.1.label', 'Online payment')
            ->assertJsonPath('data.rows.1.sales', 45_000)
            ->assertJsonPath('data.totals.sales', 141_000)
            ->assertJsonPath('data.totals.profit', 81_000)
            ->assertJsonPath('data.others', null);

        $this->accounting('breakdown', self::OCTOBER + ['by' => 'category'])
            ->assertOk()
            ->assertJsonPath('data.rows.0.label', 'Fire safety')
            ->assertJsonPath('data.rows.1.label', 'Blankets');

        $this->accounting('breakdown', self::OCTOBER + ['by' => 'source'])
            ->assertOk()
            ->assertJsonPath('data.rows.0.label', 'Cart');
    }

    public function test_the_breakdown_by_expense_category(): void
    {
        $this->month();

        $this->accounting('breakdown', self::OCTOBER + ['by' => 'expense_category'])
            ->assertOk()
            ->assertJsonPath('data.measure', 'expenses')
            ->assertJsonPath('data.rows.0', ['key' => ExpenseCategory::query()->where('name', 'Rent')->value('id'), 'label' => 'Rent', 'count' => 1, 'amount' => 30_000, 'share_percent' => 85.7])
            ->assertJsonPath('data.rows.1.label', 'Marketing')
            ->assertJsonPath('data.totals', ['count' => 2, 'amount' => 35_000]);

        $this->accounting('breakdown', self::OCTOBER)->assertUnprocessable()->assertJsonValidationErrors('by');
    }

    public function test_cash_shows_what_came_in_what_is_owed_and_what_went_back(): void
    {
        $this->month();

        $this->accounting('cash', self::OCTOBER)
            ->assertOk()
            ->assertJsonPath('data.sales.billed', 159_500)
            ->assertJsonPath('data.sales.collected', 159_500)
            ->assertJsonPath('data.sales.due', 0)
            ->assertJsonPath('data.outstanding.with_courier', ['orders' => 1, 'due' => 20_000])
            ->assertJsonPath('data.outstanding.not_shipped', ['orders' => 0, 'due' => 0])
            ->assertJsonPath('data.outstanding.total', 20_000)
            ->assertJsonPath('data.refunds_paid', ['count' => 1, 'amount' => 5_000]);
    }

    public function test_stock_shows_what_was_bought_and_what_is_on_the_shelf(): void
    {
        DB::table('product_variants')->update(['stock' => 0]);
        $this->extinguisher->variants()->firstOrFail()->forceFill(['stock' => 5, 'cost_price' => 10_000, 'price' => 20_000, 'discount_price' => null])->save();
        $this->blanket->variants()->firstOrFail()->forceFill(['stock' => 2, 'cost_price' => null, 'price' => 15_000, 'discount_price' => 12_000])->save();

        $entry = DB::table('purchase_entries')->insertGetId([
            'received_on' => '2026-10-12', 'total_cost' => 80_000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_entry_items')->insert([
            'purchase_entry_id' => $entry, 'product_variant_id' => $this->extinguisher->variants()->firstOrFail()->id, 'quantity' => 4, 'unit_cost' => 20_000,
        ]);

        $this->accounting('stock', self::OCTOBER)
            ->assertOk()
            ->assertJsonPath('data.purchases', ['entries' => 1, 'units' => 4, 'cost' => 80_000])
            ->assertJsonPath('data.on_hand', [
                'variants' => 2,
                'units' => 7,
                'cost_value' => 50_000,
                'retail_value' => 124_000,
                'potential_profit' => 74_000,
                'variants_without_cost' => 1,
            ]);
    }

    public function test_the_profit_and_loss_statement(): void
    {
        $this->month();

        $response = $this->accounting('profit-and-loss', self::OCTOBER)->assertOk();

        $this->assertSame(
            ['gross_sales', 'discounts', 'net_sales', 'delivery_income', 'refunds', 'revenue', 'cost_of_goods', 'gross_profit',
                'courier_charges', 'expense:Marketing', 'expense:Rent', 'operating_costs', 'net_profit', 'vat_collected'],
            array_column($response->json('data.lines'), 'key'),
        );

        $response
            ->assertJsonPath('data.lines.9.previous', 0)
            ->assertJsonPath('data.lines.10.label', 'Less: Rent')
            ->assertJsonPath('data.lines.10.amount', 30_000)
            ->assertJsonPath('data.lines.10.previous', 1_000)
            ->assertJsonPath('data.lines.12.kind', 'total')
            ->assertJsonPath('data.lines.12.amount', 40_000)
            ->assertJsonPath('data.lines.13.kind', 'memo');
    }

    public function test_the_profit_and_loss_downloads_as_a_file(): void
    {
        $this->month();

        foreach (['xlsx', 'csv'] as $format) {
            $response = $this->accounting('profit-and-loss', self::OCTOBER + ['format' => $format])->assertOk();

            $this->assertStringContainsString(
                "profit-and-loss-2026-10-01-to-2026-10-31.{$format}",
                (string) $response->headers->get('content-disposition'),
            );
        }

        $csv = $this->accounting('profit-and-loss', self::OCTOBER + ['format' => 'csv'])->streamedContent();

        $this->assertStringContainsString('Net profit', $csv);
        $this->assertStringContainsString('400', $csv, 'Files are in taka: ৳400 net profit.');
    }

    public function test_it_takes_the_accounting_permission(): void
    {
        $this->asFreshRequest()
            ->withToken($this->tokenFor(User::factory()->withPermissions(PermissionName::ReportsView, PermissionName::DashboardView)->create()))
            ->getJson(route('api.v1.admin.accounting.summary'))
            ->assertForbidden();
    }
}
