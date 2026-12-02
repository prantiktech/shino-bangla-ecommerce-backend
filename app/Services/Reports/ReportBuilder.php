<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Enums\ReportType;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds every report from the same figures the orders themselves carry.
 *
 * Reports are read off the snapshots on each order line - the price, the VAT
 * rate and the cost as they were at the time - never off today's catalogue. A
 * price rise must not change what last month earned.
 *
 * Orders that were cancelled, returned or refunded are left out everywhere:
 * they are not sales. The one exception is the order report, which lists
 * everything because reconciling is exactly when you need to see them.
 *
 * Each report comes back as columns plus rows, so the JSON endpoint and the
 * spreadsheet writer share one definition and cannot disagree.
 *
 * Profit columns are dropped for readers without `profit.view`: from the
 * columns, every row and the totals, so a file cannot carry them either.
 */
class ReportBuilder
{
    /** Columns that state profit; see {@see ReportType::showsProfit()}. */
    public const array PROFIT_COLUMNS = ['margin'];

    /**
     * @param  array<string, mixed>  $filters
     * @return array{type: string, label: string, columns: list<array{key: string, label: string, type: string}>, rows: list<array<string, mixed>>, totals: array<string, mixed>, range: array<string, string|null>}
     */
    public function build(ReportType $type, Carbon $from, Carbon $to, array $filters = [], bool $withProfit = true): array
    {
        [$columns, $rows, $totals] = match ($type) {
            ReportType::Sales => $this->sales($from, $to),
            ReportType::Product => $this->product($from, $to),
            ReportType::Inventory => $this->inventory(),
            ReportType::Customer => $this->customer($from, $to),
            ReportType::Order => $this->orders($from, $to, $filters),
            ReportType::Coupon => $this->coupon($from, $to),
            ReportType::Tax => $this->tax($from, $to),
            ReportType::Revenue => $this->revenue($from, $to),
        };

        if (! $withProfit) {
            $columns = array_values(array_filter(
                $columns,
                static fn (array $column): bool => ! in_array($column['key'], self::PROFIT_COLUMNS, true),
            ));
            $rows = array_map(static fn (array $row): array => array_diff_key($row, array_flip(self::PROFIT_COLUMNS)), $rows);
            $totals = array_diff_key($totals, array_flip(self::PROFIT_COLUMNS));
        }

        return [
            'type' => $type->value,
            'label' => $type->label(),
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $totals,
            'range' => $type->isDated()
                ? ['from' => $from->toDateString(), 'to' => $to->toDateString()]
                : ['from' => null, 'to' => null],
        ];
    }

    /**
     * @return array{0: list<array{key: string, label: string, type: string}>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    protected function sales(Carbon $from, Carbon $to): array
    {
        $rows = $this->soldOrders($from, $to)
            ->toBase()
            ->selectRaw('date(placed_at) as day, count(*) as orders, coalesce(sum(subtotal), 0) as subtotal, coalesce(sum(discount_total), 0) as discount, coalesce(sum(vat_total), 0) as vat, coalesce(sum(shipping_total), 0) as shipping, coalesce(sum(grand_total), 0) as gross')
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $items = array_values($rows->map(static fn ($row): array => [
            'date' => (string) $row->day,
            'orders' => (int) $row->orders,
            'subtotal' => (int) $row->subtotal,
            'discount' => (int) $row->discount,
            'vat' => (int) $row->vat,
            'shipping' => (int) $row->shipping,
            'gross' => (int) $row->gross,
            'revenue' => (int) $row->gross - (int) $row->vat,
        ])->all());

        return [
            [
                ['key' => 'date', 'label' => 'Date', 'type' => 'date'],
                ['key' => 'orders', 'label' => 'Orders', 'type' => 'number'],
                ['key' => 'subtotal', 'label' => 'Goods', 'type' => 'money'],
                ['key' => 'discount', 'label' => 'Discount', 'type' => 'money'],
                ['key' => 'vat', 'label' => 'VAT', 'type' => 'money'],
                ['key' => 'shipping', 'label' => 'Delivery', 'type' => 'money'],
                ['key' => 'gross', 'label' => 'Total taken', 'type' => 'money'],
                ['key' => 'revenue', 'label' => 'Revenue (ex VAT)', 'type' => 'money'],
            ],
            $items,
            $this->sum($items, ['orders', 'subtotal', 'discount', 'vat', 'shipping', 'gross', 'revenue']),
        ];
    }

    /**
     * @return array{0: list<array{key: string, label: string, type: string}>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    protected function product(Carbon $from, Carbon $to): array
    {
        $rows = $this->soldLines($from, $to)
            ->selectRaw('order_items.product_id, max(order_items.product_name) as name, max(order_items.sku) as sku, sum(order_items.quantity) as quantity, sum(order_items.line_total - order_items.vat_amount) as revenue, sum(coalesce(order_items.unit_cost, 0) * order_items.quantity) as cost')
            ->groupBy('order_items.product_id')
            ->orderByDesc('quantity')
            ->get();

        $items = array_values($rows->map(static fn ($row): array => [
            'product_id' => $row->product_id === null ? null : (int) $row->product_id,
            'name' => (string) $row->name,
            'sku' => (string) $row->sku,
            'quantity' => (int) $row->quantity,
            'revenue' => (int) $row->revenue,
            'cost' => (int) $row->cost,
            'margin' => (int) $row->revenue - (int) $row->cost,
        ])->all());

        return [
            [
                ['key' => 'name', 'label' => 'Product', 'type' => 'string'],
                ['key' => 'sku', 'label' => 'SKU', 'type' => 'string'],
                ['key' => 'quantity', 'label' => 'Units', 'type' => 'number'],
                ['key' => 'revenue', 'label' => 'Revenue (ex VAT)', 'type' => 'money'],
                ['key' => 'cost', 'label' => 'Cost', 'type' => 'money'],
                ['key' => 'margin', 'label' => 'Margin', 'type' => 'money'],
            ],
            $items,
            $this->sum($items, ['quantity', 'revenue', 'cost', 'margin']),
        ];
    }

    /**
     * @return array{0: list<array{key: string, label: string, type: string}>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    protected function inventory(): array
    {
        $rows = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->selectRaw('product_variants.id, products.name, product_variants.sku, product_variants.stock, coalesce(product_variants.cost_price, 0) as cost_price, coalesce(product_variants.cost_price, 0) * product_variants.stock as value')
            ->orderBy('product_variants.stock')
            ->get();

        $items = array_values($rows->map(static fn ($row): array => [
            'variant_id' => (int) $row->id,
            'name' => (string) $row->name,
            'sku' => (string) $row->sku,
            'stock' => (int) $row->stock,
            'cost_price' => (int) $row->cost_price,
            'value' => (int) $row->value,
        ])->all());

        return [
            [
                ['key' => 'name', 'label' => 'Product', 'type' => 'string'],
                ['key' => 'sku', 'label' => 'SKU', 'type' => 'string'],
                ['key' => 'stock', 'label' => 'On hand', 'type' => 'number'],
                ['key' => 'cost_price', 'label' => 'Unit cost', 'type' => 'money'],
                ['key' => 'value', 'label' => 'Stock value', 'type' => 'money'],
            ],
            $items,
            $this->sum($items, ['stock', 'value']),
        ];
    }

    /**
     * @return array{0: list<array{key: string, label: string, type: string}>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    protected function customer(Carbon $from, Carbon $to): array
    {
        $rows = $this->soldOrders($from, $to)
            ->toBase()
            ->selectRaw('user_id, max(contact_name) as name, max(contact_phone) as phone, count(*) as orders, coalesce(sum(grand_total), 0) as spent, max(placed_at) as last_order')
            ->groupBy('user_id')
            ->orderByDesc('spent')
            ->get();

        $emails = User::query()
            ->whereIn('id', $rows->pluck('user_id')->filter()->all())
            ->pluck('email', 'id');

        $items = array_values($rows->map(static fn ($row) => [
            'customer_id' => $row->user_id === null ? null : (int) $row->user_id,
            'name' => (string) $row->name,
            'phone' => (string) $row->phone,
            'email' => $row->user_id === null ? null : ($emails[$row->user_id] ?? null),
            'orders' => (int) $row->orders,
            'spent' => (int) $row->spent,
            'average_order' => (int) $row->orders === 0 ? 0 : intdiv((int) $row->spent, (int) $row->orders),
            'last_order' => (string) $row->last_order,
        ])->all());

        return [
            [
                ['key' => 'name', 'label' => 'Customer', 'type' => 'string'],
                ['key' => 'phone', 'label' => 'Mobile', 'type' => 'string'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'string'],
                ['key' => 'orders', 'label' => 'Orders', 'type' => 'number'],
                ['key' => 'spent', 'label' => 'Spent', 'type' => 'money'],
                ['key' => 'average_order', 'label' => 'Average order', 'type' => 'money'],
                ['key' => 'last_order', 'label' => 'Last order', 'type' => 'date'],
            ],
            $items,
            $this->sum($items, ['orders', 'spent']),
        ];
    }

    /**
     * Every order in the range, lost ones included - this is the report people
     * reconcile against, so nothing is hidden from it.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: list<array{key: string, label: string, type: string}>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    protected function orders(Carbon $from, Carbon $to, array $filters): array
    {
        $query = Order::query()->whereBetween('placed_at', [$from, $to]);

        $status = OrderStatus::tryFrom((string) ($filters['status'] ?? ''));

        if ($status !== null) {
            $query->where('status', $status);
        }

        $items = array_values($query
            ->orderBy('placed_at')
            ->get()
            ->map(static fn (Order $order): array => [
                'number' => $order->number,
                'placed_at' => $order->placed_at->toDateTimeString(),
                'customer' => $order->contact_name,
                'phone' => $order->contact_phone,
                'status' => $order->status->value,
                'payment_status' => $order->payment_status->value,
                'payment_method' => $order->payment_method->value,
                'subtotal' => $order->subtotal,
                'discount' => $order->discount_total,
                'vat' => $order->vat_total,
                'shipping' => $order->shipping_total,
                'grand_total' => $order->grand_total,
                'amount_paid' => $order->amount_paid,
                'amount_due' => $order->amountDue(),
            ])->all());

        return [
            [
                ['key' => 'number', 'label' => 'Order', 'type' => 'string'],
                ['key' => 'placed_at', 'label' => 'Placed', 'type' => 'datetime'],
                ['key' => 'customer', 'label' => 'Customer', 'type' => 'string'],
                ['key' => 'phone', 'label' => 'Mobile', 'type' => 'string'],
                ['key' => 'status', 'label' => 'Status', 'type' => 'string'],
                ['key' => 'payment_status', 'label' => 'Payment', 'type' => 'string'],
                ['key' => 'payment_method', 'label' => 'Method', 'type' => 'string'],
                ['key' => 'subtotal', 'label' => 'Goods', 'type' => 'money'],
                ['key' => 'discount', 'label' => 'Discount', 'type' => 'money'],
                ['key' => 'vat', 'label' => 'VAT', 'type' => 'money'],
                ['key' => 'shipping', 'label' => 'Delivery', 'type' => 'money'],
                ['key' => 'grand_total', 'label' => 'Total', 'type' => 'money'],
                ['key' => 'amount_paid', 'label' => 'Paid', 'type' => 'money'],
                ['key' => 'amount_due', 'label' => 'Due', 'type' => 'money'],
            ],
            $items,
            $this->sum($items, ['subtotal', 'discount', 'vat', 'shipping', 'grand_total', 'amount_paid', 'amount_due']),
        ];
    }

    /**
     * @return array{0: list<array{key: string, label: string, type: string}>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    protected function coupon(Carbon $from, Carbon $to): array
    {
        $rows = DB::table('coupon_redemptions')
            ->join('orders', 'orders.id', '=', 'coupon_redemptions.order_id')
            ->join('coupons', 'coupons.id', '=', 'coupon_redemptions.coupon_id')
            ->whereBetween('orders.placed_at', [$from, $to])
            ->whereNotIn('orders.status', $this->lostStatuses())
            ->selectRaw('coupons.code, count(*) as uses, coalesce(sum(coupon_redemptions.amount), 0) as discount, coalesce(sum(orders.grand_total), 0) as revenue')
            ->groupBy('coupons.code')
            ->orderByDesc('uses')
            ->get();

        $items = array_values($rows->map(static fn ($row): array => [
            'code' => (string) $row->code,
            'uses' => (int) $row->uses,
            'discount' => (int) $row->discount,
            'revenue' => (int) $row->revenue,
        ])->all());

        return [
            [
                ['key' => 'code', 'label' => 'Coupon', 'type' => 'string'],
                ['key' => 'uses', 'label' => 'Times used', 'type' => 'number'],
                ['key' => 'discount', 'label' => 'Given away', 'type' => 'money'],
                ['key' => 'revenue', 'label' => 'Orders worth', 'type' => 'money'],
            ],
            $items,
            $this->sum($items, ['uses', 'discount', 'revenue']),
        ];
    }

    /**
     * VAT at each rate, from the rates the orders recorded - not from today's
     * category settings, which may since have changed.
     *
     * @return array{0: list<array{key: string, label: string, type: string}>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    protected function tax(Carbon $from, Carbon $to): array
    {
        $rows = $this->soldLines($from, $to)
            ->selectRaw('order_items.vat_rate_bp, sum(order_items.line_total - order_items.vat_amount) as net, sum(order_items.vat_amount) as vat')
            ->groupBy('order_items.vat_rate_bp')
            ->orderBy('order_items.vat_rate_bp')
            ->get();

        $items = array_values($rows->map(static fn ($row): array => [
            'rate' => (int) $row->vat_rate_bp / 100,
            'vat_rate_bp' => (int) $row->vat_rate_bp,
            'net' => (int) $row->net,
            'vat' => (int) $row->vat,
        ])->all());

        // Delivery can carry VAT of its own, and the taxman wants that too.
        $shippingVat = (int) $this->soldOrders($from, $to)->toBase()->sum('shipping_vat');

        if ($shippingVat > 0) {
            $items[] = [
                'rate' => null,
                'vat_rate_bp' => null,
                'net' => (int) $this->soldOrders($from, $to)->toBase()->sum('shipping_total'),
                'vat' => $shippingVat,
            ];
        }

        return [
            [
                ['key' => 'rate', 'label' => 'Rate (%)', 'type' => 'number'],
                ['key' => 'net', 'label' => 'Net of VAT', 'type' => 'money'],
                ['key' => 'vat', 'label' => 'VAT collected', 'type' => 'money'],
            ],
            $items,
            $this->sum($items, ['net', 'vat']),
        ];
    }

    /**
     * @return array{0: list<array{key: string, label: string, type: string}>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    protected function revenue(Carbon $from, Carbon $to): array
    {
        $revenue = $this->soldOrders($from, $to)
            ->toBase()
            ->selectRaw($this->orderMonth().' as month, count(*) as orders, coalesce(sum(grand_total - vat_total), 0) as revenue')
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        $costs = $this->soldLines($from, $to)
            ->selectRaw($this->joinedOrderMonth().' as month, sum(coalesce(order_items.unit_cost, 0) * order_items.quantity) as cost')
            ->groupBy('month')
            ->pluck('cost', 'month');

        $items = array_values($revenue->map(static function ($row) use ($costs): array {
            $cost = (int) ($costs[$row->month] ?? 0);

            return [
                'month' => (string) $row->month,
                'orders' => (int) $row->orders,
                'revenue' => (int) $row->revenue,
                'cost' => $cost,
                'margin' => (int) $row->revenue - $cost,
            ];
        })->all());

        return [
            [
                ['key' => 'month', 'label' => 'Month', 'type' => 'string'],
                ['key' => 'orders', 'label' => 'Orders', 'type' => 'number'],
                ['key' => 'revenue', 'label' => 'Revenue (ex VAT)', 'type' => 'money'],
                ['key' => 'cost', 'label' => 'Cost of goods', 'type' => 'money'],
                ['key' => 'margin', 'label' => 'Margin', 'type' => 'money'],
            ],
            $items,
            $this->sum($items, ['orders', 'revenue', 'cost', 'margin']),
        ];
    }

    /**
     * Order lines that count as sales.
     */
    protected function soldLines(Carbon $from, Carbon $to): \Illuminate\Database\Query\Builder
    {
        return DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereBetween('orders.placed_at', [$from, $to])
            ->whereNotIn('orders.status', $this->lostStatuses());
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Order>
     */
    protected function soldOrders(Carbon $from, Carbon $to): \Illuminate\Database\Eloquent\Builder
    {
        return Order::query()
            ->whereBetween('placed_at', [$from, $to])
            ->whereNotIn('status', $this->lostStatuses());
    }

    /**
     * @return list<string>
     */
    protected function lostStatuses(): array
    {
        return array_values(array_map(
            static fn (OrderStatus $status): string => $status->value,
            array_filter(OrderStatus::cases(), static fn (OrderStatus $status): bool => ! $status->countsAsSold()),
        ));
    }

    /**
     * MySQL and sqlite spell "the month of this date" differently, and the
     * tests run on one while production runs on the other.
     *
     * Written out per table rather than built from a column name, so the
     * expression stays a literal string and nothing from a request can ever
     * reach it.
     *
     * @return literal-string
     */
    protected function orderMonth(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', placed_at)"
            : "date_format(placed_at, '%Y-%m')";
    }

    /**
     * @return literal-string
     */
    protected function joinedOrderMonth(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', orders.placed_at)"
            : "date_format(orders.placed_at, '%Y-%m')";
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $keys
     * @return array<string, int>
     */
    protected function sum(array $rows, array $keys): array
    {
        $totals = [];

        foreach ($keys as $key) {
            $totals[$key] = (int) Collection::make($rows)->sum($key);
        }

        return $totals;
    }
}
