<?php

namespace App\Services\Accounting;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentState;
use App\Enums\RefundState;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Every figure on the accounting page, worked out from what the orders
 * themselves recorded.
 *
 * Money is in poisha. The definitions, used everywhere on the page:
 *
 *  - gross sales: the goods at their selling price, before discounts, VAT
 *    excluded - prices in this shop are without VAT
 *  - net sales: gross sales less discounts
 *  - revenue: net sales plus the delivery charges customers paid, less money
 *    refunded on orders that still count as sales. VAT is never revenue: it
 *    is collected for the government
 *  - cost of goods: what each item cost the shop, as recorded on the order
 *    line when it was sold
 *  - gross profit: revenue less cost of goods
 *  - courier charges: what couriers charged for the parcels they carried
 *  - expenses: what staff entered under accounting expenses, by the day it
 *    was spent
 *  - net profit: gross profit less courier charges and expenses
 *
 * An order line whose product had no cost price counts as costing nothing,
 * which makes profit look higher than it is; `missing_costs` says how much
 * of the period's sales that affects.
 */
class Ledger
{
    /**
     * Orders that count as sales in the period.
     *
     * @return Builder<Order>
     */
    public function orders(AccountingPeriod $period): Builder
    {
        return Order::query()
            ->whereNotIn('orders.status', $this->lostStatuses())
            ->whereBetween($period->basis->column(), [$period->from, $period->to]);
    }

    /**
     * The headline figures for a period.
     *
     * @return array<string, int|float|null>
     */
    public function figures(AccountingPeriod $period): array
    {
        $orderIds = $this->orders($period)->select('orders.id');

        $orders = $this->orders($period)->toBase()->selectRaw(
            'count(*) as orders, coalesce(sum(subtotal), 0) as gross_sales, coalesce(sum(discount_total), 0) as discounts, '
            .'coalesce(sum(shipping_total), 0) as shipping, coalesce(sum(vat_total), 0) as vat, coalesce(sum(grand_total), 0) as billed'
        )->first();

        $lines = DB::table('order_items')->whereIn('order_id', $orderIds)->selectRaw(
            'coalesce(sum(quantity), 0) as items, coalesce(sum(coalesce(unit_cost, 0) * quantity), 0) as cost, '
            .'coalesce(sum(case when unit_cost is null then 1 else 0 end), 0) as uncosted_lines, '
            .'coalesce(sum(case when unit_cost is null then line_total - vat_amount else 0 end), 0) as uncosted_sales'
        )->first();

        $count = (int) ($orders->orders ?? 0);
        $grossSales = (int) ($orders->gross_sales ?? 0);
        $discounts = (int) ($orders->discounts ?? 0);
        $shipping = (int) ($orders->shipping ?? 0);
        $refunds = (int) DB::table('refunds')->whereIn('order_id', $orderIds)->where('state', RefundState::Completed->value)->sum('amount');
        $cost = (int) ($lines->cost ?? 0);
        $courier = (int) DB::table('shipments')->whereIn('order_id', $orderIds)->sum('delivery_charge');
        $expenses = (int) $this->expenses($period)->sum('amount');

        $netSales = $grossSales - $discounts;
        $revenue = $netSales + $shipping - $refunds;
        $grossProfit = $revenue - $cost;
        $netProfit = $grossProfit - $courier - $expenses;

        return [
            'orders' => $count,
            'items_sold' => (int) ($lines->items ?? 0),
            'gross_sales' => $grossSales,
            'discounts' => $discounts,
            'net_sales' => $netSales,
            'delivery_income' => $shipping,
            'refunds' => $refunds,
            'revenue' => $revenue,
            'vat_collected' => (int) ($orders->vat ?? 0),
            'customers_paid' => (int) ($orders->billed ?? 0),
            'cost_of_goods' => $cost,
            'gross_profit' => $grossProfit,
            'gross_margin_percent' => $this->percent($grossProfit, $revenue),
            'courier_charges' => $courier,
            'expenses' => $expenses,
            'operating_costs' => $courier + $expenses,
            'net_profit' => $netProfit,
            'net_margin_percent' => $this->percent($netProfit, $revenue),
            'average_order_value' => $count === 0 ? 0 : intdiv((int) ($orders->billed ?? 0), $count),
            'average_profit_per_order' => $count === 0 ? 0 : intdiv($grossProfit, $count),
            'average_net_profit_per_order' => $count === 0 ? 0 : intdiv($netProfit, $count),
            'uncosted_lines' => (int) ($lines->uncosted_lines ?? 0),
            'uncosted_sales' => (int) ($lines->uncosted_sales ?? 0),
        ];
    }

    /**
     * The figures that change over time, one entry per day that had any,
     * keyed `Y-m-d`.
     *
     * @return array<string, array{orders: int, net_sales: int, revenue: int, cost_of_goods: int, gross_profit: int, courier_charges: int, expenses: int, net_profit: int}>
     */
    public function daily(AccountingPeriod $period): array
    {
        $day = $period->basis->dayExpression();
        $orderIds = $this->orders($period)->select('orders.id');

        $orders = $this->orders($period)->toBase()
            ->selectRaw("{$day} as day, count(*) as orders, coalesce(sum(subtotal - discount_total), 0) as net_sales, coalesce(sum(shipping_total), 0) as shipping")
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $cost = $this->joinedToOrders('order_items', $orderIds)
            ->selectRaw("{$day} as day, coalesce(sum(coalesce(order_items.unit_cost, 0) * order_items.quantity), 0) as total")
            ->groupBy('day')
            ->pluck('total', 'day');

        $refunds = $this->joinedToOrders('refunds', $orderIds)
            ->where('refunds.state', RefundState::Completed->value)
            ->selectRaw("{$day} as day, coalesce(sum(refunds.amount), 0) as total")
            ->groupBy('day')
            ->pluck('total', 'day');

        $courier = $this->joinedToOrders('shipments', $orderIds)
            ->selectRaw("{$day} as day, coalesce(sum(shipments.delivery_charge), 0) as total")
            ->groupBy('day')
            ->pluck('total', 'day');

        $expenses = $this->expenses($period)
            ->selectRaw('date(spent_on) as day, coalesce(sum(amount), 0) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $days = array_unique(array_merge(
            $orders->keys()->all(),
            $cost->keys()->all(),
            $refunds->keys()->all(),
            $courier->keys()->all(),
            $expenses->keys()->all(),
        ));

        $result = [];

        foreach ($days as $key) {
            $key = (string) $key;
            $row = $orders->get($key);
            $netSales = (int) ($row->net_sales ?? 0);
            $revenue = $netSales + (int) ($row->shipping ?? 0) - (int) ($refunds[$key] ?? 0);
            $goods = (int) ($cost[$key] ?? 0);
            $carriage = (int) ($courier[$key] ?? 0);
            $spent = (int) ($expenses[$key] ?? 0);

            $result[$key] = [
                'orders' => (int) ($row->orders ?? 0),
                'net_sales' => $netSales,
                'revenue' => $revenue,
                'cost_of_goods' => $goods,
                'gross_profit' => $revenue - $goods,
                'courier_charges' => $carriage,
                'expenses' => $spent,
                'net_profit' => $revenue - $goods - $carriage - $spent,
            ];
        }

        return $result;
    }

    /**
     * Sales, cost and profit per product, from the order lines: the goods
     * only, after discount and without VAT. Delivery charges belong to no
     * product, so they are not here.
     *
     * @return list<array{key: int|string|null, label: string, orders: int, quantity: int, sales: int, cost: int, profit: int}>
     */
    public function byProduct(AccountingPeriod $period): array
    {
        $rows = DB::table('order_items')
            ->whereIn('order_id', $this->orders($period)->select('orders.id'))
            ->selectRaw('product_id, max(product_name) as name, count(distinct order_id) as orders, coalesce(sum(quantity), 0) as quantity, '
                .'coalesce(sum(line_total - vat_amount), 0) as sales, coalesce(sum(coalesce(unit_cost, 0) * quantity), 0) as cost')
            ->groupBy('product_id')
            ->get();

        return array_values($rows->map(fn (object $row): array => $this->lineRow(
            $row->product_id === null ? null : (int) $row->product_id,
            (string) $row->name,
            $row,
        ))->all());
    }

    /**
     * The same per category - the category the product is in now.
     *
     * @return list<array{key: int|string|null, label: string, orders: int, quantity: int, sales: int, cost: int, profit: int}>
     */
    public function byCategory(AccountingPeriod $period): array
    {
        $rows = DB::table('order_items')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->whereIn('order_items.order_id', $this->orders($period)->select('orders.id'))
            ->selectRaw('categories.id as category_id, max(categories.name) as name, count(distinct order_items.order_id) as orders, '
                .'coalesce(sum(order_items.quantity), 0) as quantity, coalesce(sum(order_items.line_total - order_items.vat_amount), 0) as sales, '
                .'coalesce(sum(coalesce(order_items.unit_cost, 0) * order_items.quantity), 0) as cost')
            ->groupBy('categories.id')
            ->get();

        return array_values($rows->map(fn (object $row): array => $this->lineRow(
            $row->category_id === null ? null : (int) $row->category_id,
            $row->name === null ? 'Uncategorised' : (string) $row->name,
            $row,
        ))->all());
    }

    /**
     * Revenue, cost and profit per whole-order attribute - how it was paid,
     * where it came from, where it went. These add up to the summary's
     * revenue and gross profit.
     *
     * @param  'payment_method'|'source'|'district'  $dimension
     * @return list<array{key: int|string|null, label: string, orders: int, quantity: int, sales: int, cost: int, profit: int}>
     */
    public function byOrder(AccountingPeriod $period, string $dimension): array
    {
        $column = match ($dimension) {
            'payment_method' => 'orders.payment_method',
            'source' => 'orders.source',
            'district' => 'orders.district_id',
        };

        $lineTotals = DB::table('order_items')
            ->selectRaw('order_id, coalesce(sum(quantity), 0) as quantity, coalesce(sum(coalesce(unit_cost, 0) * quantity), 0) as cost')
            ->groupBy('order_id');

        $refunds = DB::table('refunds')
            ->where('state', RefundState::Completed->value)
            ->selectRaw('order_id, coalesce(sum(amount), 0) as refunded')
            ->groupBy('order_id');

        $rows = $this->orders($period)->toBase()
            ->leftJoinSub($lineTotals, 'line_totals', 'line_totals.order_id', '=', 'orders.id')
            ->leftJoinSub($refunds, 'refund_totals', 'refund_totals.order_id', '=', 'orders.id')
            ->selectRaw("{$column} as dimension, count(*) as orders, coalesce(sum(line_totals.quantity), 0) as quantity, "
                .'coalesce(sum(orders.subtotal - orders.discount_total + orders.shipping_total - coalesce(refund_totals.refunded, 0)), 0) as sales, '
                .'coalesce(sum(line_totals.cost), 0) as cost')
            ->groupBy('dimension')
            ->get();

        $districts = $dimension === 'district'
            ? DB::table('locations')->whereIn('id', $rows->pluck('dimension')->filter()->all())->pluck('name', 'id')
            : collect();

        return array_values($rows->map(function (object $row) use ($dimension, $districts): array {
            $key = $row->dimension;

            $label = match ($dimension) {
                'payment_method' => PaymentMethod::tryFrom((string) $key)?->label() ?? (string) $key,
                'source' => OrderSource::tryFrom((string) $key)?->label() ?? (string) $key,
                'district' => $key === null ? 'No district' : (string) ($districts[$key] ?? 'Unknown district'),
            };

            return $this->lineRow($dimension === 'district' && $key !== null ? (int) $key : $key, $label, $row);
        })->all());
    }

    /**
     * Expenses per category.
     *
     * @return list<array{key: int, label: string, count: int, amount: int}>
     */
    public function expensesByCategory(AccountingPeriod $period): array
    {
        $rows = $this->expenses($period)
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->selectRaw('expense_categories.id as id, max(expense_categories.name) as name, count(*) as entries, coalesce(sum(expenses.amount), 0) as amount')
            ->groupBy('expense_categories.id')
            ->get();

        return array_values($rows->map(static fn (object $row): array => [
            'key' => (int) $row->id,
            'label' => (string) $row->name,
            'count' => (int) $row->entries,
            'amount' => (int) $row->amount,
        ])->all());
    }

    /**
     * Where the money is: what the period's sales have brought in and what is
     * still owed on them, what is owed on every order still in progress, and
     * what went back out.
     *
     * @return array<string, mixed>
     */
    public function cash(AccountingPeriod $period): array
    {
        $due = 'case when orders.grand_total > orders.amount_paid then orders.grand_total - orders.amount_paid else 0 end';

        $methods = $this->orders($period)->toBase()
            ->selectRaw("orders.payment_method as method, count(*) as orders, coalesce(sum(orders.grand_total), 0) as billed, coalesce(sum(orders.amount_paid), 0) as collected, coalesce(sum({$due}), 0) as due")
            ->groupBy('method')
            ->get();

        $byMethod = array_values($methods->map(static fn (object $row): array => [
            'method' => (string) $row->method,
            'label' => PaymentMethod::tryFrom((string) $row->method)?->label() ?? (string) $row->method,
            'orders' => (int) $row->orders,
            'billed' => (int) $row->billed,
            'collected' => (int) $row->collected,
            'due' => (int) $row->due,
        ])->all());

        $stages = [
            'not_shipped' => [OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Packed, OrderStatus::OnHold],
            'with_courier' => [OrderStatus::Shipped],
            'delivered' => [OrderStatus::Delivered],
        ];

        $outstanding = [];

        foreach ($stages as $stage => $statuses) {
            $row = DB::table('orders')
                ->whereIn('status', array_map(static fn (OrderStatus $status): string => $status->value, $statuses))
                ->whereColumn('grand_total', '>', 'amount_paid')
                ->selectRaw("count(*) as orders, coalesce(sum({$due}), 0) as due")
                ->first();

            $outstanding[$stage] = ['orders' => (int) ($row->orders ?? 0), 'due' => (int) ($row->due ?? 0)];
        }

        $refunds = DB::table('refunds')
            ->where('state', RefundState::Completed->value)
            ->whereBetween('completed_at', [$period->from, $period->to])
            ->selectRaw('count(*) as refunds, coalesce(sum(amount), 0) as amount')
            ->first();

        $online = DB::table('payments')
            ->where('state', PaymentState::Validated->value)
            ->whereBetween('validated_at', [$period->from, $period->to])
            ->selectRaw('count(*) as payments, coalesce(sum(coalesce(amount_received, amount)), 0) as amount')
            ->first();

        return [
            'sales' => [
                'billed' => array_sum(array_column($byMethod, 'billed')),
                'collected' => array_sum(array_column($byMethod, 'collected')),
                'due' => array_sum(array_column($byMethod, 'due')),
                'by_payment_method' => $byMethod,
            ],
            'outstanding' => $outstanding + [
                'total' => array_sum(array_column($outstanding, 'due')),
            ],
            'refunds_paid' => ['count' => (int) ($refunds->refunds ?? 0), 'amount' => (int) ($refunds->amount ?? 0)],
            'online_payments_received' => ['count' => (int) ($online->payments ?? 0), 'amount' => (int) ($online->amount ?? 0)],
        ];
    }

    /**
     * Stock bought in the period, and what is on the shelf now.
     *
     * @return array<string, mixed>
     */
    public function stock(AccountingPeriod $period): array
    {
        $entries = DB::table('purchase_entries')
            ->whereBetween('received_on', [$period->from->toDateString(), $period->to->toDateString()]);

        $purchases = (clone $entries)->selectRaw('count(*) as entries, coalesce(sum(total_cost), 0) as cost')->first();
        $units = (int) DB::table('purchase_entry_items')->whereIn('purchase_entry_id', (clone $entries)->select('id'))->sum('quantity');

        $shelf = DB::table('product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->whereNull('product_variants.deleted_at')
            ->whereNull('products.deleted_at')
            ->where('product_variants.stock', '>', 0)
            ->selectRaw('count(*) as variants, coalesce(sum(product_variants.stock), 0) as units, '
                .'coalesce(sum(product_variants.stock * coalesce(product_variants.cost_price, 0)), 0) as cost_value, '
                .'coalesce(sum(product_variants.stock * case when product_variants.discount_price is not null and product_variants.discount_price < product_variants.price '
                .'then product_variants.discount_price else product_variants.price end), 0) as retail_value, '
                .'coalesce(sum(case when product_variants.cost_price is null then 1 else 0 end), 0) as uncosted')
            ->first();

        $costValue = (int) ($shelf->cost_value ?? 0);
        $retailValue = (int) ($shelf->retail_value ?? 0);

        return [
            'purchases' => [
                'entries' => (int) ($purchases->entries ?? 0),
                'units' => $units,
                'cost' => (int) ($purchases->cost ?? 0),
            ],
            'on_hand' => [
                'variants' => (int) ($shelf->variants ?? 0),
                'units' => (int) ($shelf->units ?? 0),
                'cost_value' => $costValue,
                'retail_value' => $retailValue,
                'potential_profit' => $retailValue - $costValue,
                'variants_without_cost' => (int) ($shelf->uncosted ?? 0),
            ],
        ];
    }

    /**
     * Expenses in the period, by the day they were spent.
     */
    public function expenses(AccountingPeriod $period): QueryBuilder
    {
        return DB::table('expenses')
            ->whereNull('expenses.deleted_at')
            ->whereBetween('expenses.spent_on', [$period->from->toDateTimeString(), $period->to->toDateTimeString()]);
    }

    /**
     * Percent to one decimal place; null when there is nothing to divide by.
     */
    public function percent(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : round($part * 100 / $whole, 1);
    }

    /**
     * @param  Builder<Order>  $orderIds
     */
    protected function joinedToOrders(string $table, Builder $orderIds): QueryBuilder
    {
        return DB::table($table)
            ->join('orders', 'orders.id', '=', "{$table}.order_id")
            ->whereIn("{$table}.order_id", $orderIds);
    }

    /**
     * @return array{key: int|string|null, label: string, orders: int, quantity: int, sales: int, cost: int, profit: int}
     */
    protected function lineRow(int|string|null $key, string $label, object $row): array
    {
        $sales = (int) ($row->sales ?? 0);
        $cost = (int) ($row->cost ?? 0);

        return [
            'key' => $key,
            'label' => $label,
            'orders' => (int) ($row->orders ?? 0),
            'quantity' => (int) ($row->quantity ?? 0),
            'sales' => $sales,
            'cost' => $cost,
            'profit' => $sales - $cost,
        ];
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
}
