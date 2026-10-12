<?php

namespace App\Services\Analytics;

use App\Enums\OrderStatus;
use App\Enums\ProductStatus;
use App\Enums\ReviewStatus;
use App\Enums\SettingKey;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\User;
use App\Services\Catalog\ProductCatalog;
use App\Services\Settings\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The first screen staff see: how the shop is doing, and what needs doing.
 *
 * Revenue counts only orders that stand - cancelled, returned and refunded
 * ones are money the shop does not have, and a dashboard that says otherwise
 * is worse than no dashboard. VAT is excluded from revenue too: it was never
 * the shop's money.
 *
 * Every figure is a grouped query, so the screen costs a fixed number of
 * queries however many orders there are.
 */
class Dashboard
{
    public function __construct(
        protected VisitorCounter $visitors,
        protected ProductCatalog $catalog,
        protected SettingsRepository $settings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Carbon $from, Carbon $to, int $limit = 8): array
    {
        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => $this->totals($from, $to),
            'today' => $this->totals(Carbon::today(), Carbon::today()->endOfDay()),
            'orders_by_status' => $this->ordersByStatus($from, $to),
            'chart' => $this->chart($from, $to),
            'top_products' => $this->topProducts($from, $to, $limit),
            'top_districts' => $this->topDistricts($from, $to, $limit),
            'most_viewed' => $this->mostViewed($from, $to),
            'needs_attention' => $this->needsAttention(),
            'recent_orders' => $this->recentOrders(),
            'low_stock' => $this->lowStock(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function totals(Carbon $from, Carbon $to): array
    {
        $row = $this->soldOrders($from, $to)
            ->toBase()
            ->selectRaw('count(*) as orders, coalesce(sum(grand_total), 0) as gross, coalesce(sum(vat_total), 0) as vat, coalesce(sum(shipping_total), 0) as shipping')
            ->first();

        $orders = (int) ($row->orders ?? 0);
        $gross = (int) ($row->gross ?? 0);
        $vat = (int) ($row->vat ?? 0);

        return [
            'orders' => $orders,
            'gross' => $gross,
            // What the shop actually earns: the goods and the delivery, with
            // the tax it merely collects taken out.
            'revenue' => $gross - $vat,
            'vat' => $vat,
            'shipping' => (int) ($row->shipping ?? 0),
            'average_order' => $orders === 0 ? 0 : intdiv($gross, $orders),
            'visitors' => $this->visitors->visitorsBetween($from, $to),
            'new_customers' => User::query()
                ->whereBetween('created_at', [$from, $to])
                ->whereNull('deleted_at')
                ->count(),
        ];
    }

    /**
     * How many orders sit in each state right now, so staff can see what is
     * waiting for them.
     *
     * @return array<string, int>
     */
    protected function ordersByStatus(Carbon $from, Carbon $to): array
    {
        $rows = Order::query()
            ->whereBetween('placed_at', [$from, $to])
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [];

        foreach (OrderStatus::cases() as $status) {
            $counts[$status->value] = (int) ($rows[$status->value] ?? 0);
        }

        return $counts;
    }

    /**
     * Orders and revenue per day, for the graph.
     *
     * @return list<array<string, mixed>>
     */
    protected function chart(Carbon $from, Carbon $to): array
    {
        $rows = $this->soldOrders($from, $to)
            ->toBase()
            ->selectRaw('date(placed_at) as day, count(*) as orders, coalesce(sum(grand_total - vat_total), 0) as revenue')
            ->groupBy('day')
            ->pluck('revenue', 'day');

        $orders = $this->soldOrders($from, $to)
            ->toBase()
            ->selectRaw('date(placed_at) as day, count(*) as total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $visitors = $this->visitors->dailyVisitors($from, $to);

        $series = [];

        // Every day in the range appears, including the empty ones - a graph
        // that skips quiet days tells the wrong story.
        for ($day = $from->copy()->startOfDay(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();

            $series[] = [
                'date' => $key,
                'orders' => (int) ($orders[$key] ?? 0),
                'revenue' => (int) ($rows[$key] ?? 0),
                'visitors' => $visitors[$key] ?? 0,
            ];
        }

        return $series;
    }

    /**
     * What sold most, by quantity, over the range.
     *
     * @return list<array<string, mixed>>
     */
    protected function topProducts(Carbon $from, Carbon $to, int $limit = 8): array
    {
        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereBetween('orders.placed_at', [$from, $to])
            ->whereNotIn('orders.status', $this->lostStatuses())
            ->whereNotNull('order_items.product_id')
            ->selectRaw('order_items.product_id, sum(order_items.quantity) as quantity, sum(order_items.line_total) as revenue')
            ->groupBy('order_items.product_id')
            ->orderByDesc('quantity')
            ->limit($limit)
            ->get();

        $products = Product::query()
            ->withTrashed()
            ->whereIn('id', $rows->pluck('product_id')->all())
            ->with('mainImage')
            ->get(['id', 'name', 'slug'])
            ->keyBy('id');

        return array_values($rows->map(static function ($row) use ($products): array {
            $product = $products->get((int) $row->product_id);

            return [
                'product_id' => (int) $row->product_id,
                'name' => $product?->name,
                'slug' => $product?->slug,
                'image' => $product?->mainImage?->sizes['thumb'] ?? $product?->mainImage?->url,
                'quantity' => (int) $row->quantity,
                'revenue' => (int) $row->revenue,
            ];
        })->all());
    }

    /**
     * Where the orders go: the districts with the most sold orders in the
     * period, with their division and what they spent. `share` is the
     * district's percentage of the period's orders that have a district.
     *
     * Only the district is used: it is picked from a list at checkout, so it
     * is exact. The area typed inside it is free text, and not grouped here.
     *
     * @return list<array<string, mixed>>
     */
    protected function topDistricts(Carbon $from, Carbon $to, int $limit = 8): array
    {
        $orders = $this->soldOrders($from, $to)->whereNotNull('district_id');
        $total = (clone $orders)->count();

        $rows = $orders
            ->toBase()
            ->selectRaw('district_id, count(*) as orders, coalesce(sum(grand_total), 0) as sales')
            ->groupBy('district_id')
            ->orderByDesc('orders')
            ->orderBy('district_id')
            ->limit($limit)
            ->get();

        $districts = Location::query()
            ->whereIn('id', $rows->pluck('district_id')->all())
            ->with('parent:id,name')
            ->get(['id', 'name', 'name_bn', 'parent_id'])
            ->keyBy('id');

        return array_values($rows->map(static function ($row) use ($districts, $total): array {
            $district = $districts->get((int) $row->district_id);

            return [
                'district_id' => (int) $row->district_id,
                'name' => $district?->name,
                'name_bn' => $district?->name_bn,
                'division' => $district?->parent?->name,
                'orders' => (int) $row->orders,
                'sales' => (int) $row->sales,
                'share' => $total === 0 ? 0 : round(((int) $row->orders) * 100 / $total, 1),
            ];
        })->all());
    }

    /**
     * What people looked at most, which is not always what sold.
     *
     * @return list<array<string, mixed>>
     */
    protected function mostViewed(Carbon $from, Carbon $to, int $limit = 8): array
    {
        $views = $this->visitors->topProducts($from, $to, $limit);

        if ($views === []) {
            return [];
        }

        $names = Product::query()->whereIn('id', array_keys($views))->pluck('name', 'id');

        $products = [];

        foreach ($views as $productId => $count) {
            $products[] = [
                'product_id' => $productId,
                'name' => $names[$productId] ?? null,
                'views' => $count,
            ];
        }

        return $products;
    }

    /**
     * The queues: things a person has to deal with.
     *
     * @return array<string, int>
     */
    protected function needsAttention(): array
    {
        return [
            'pending_orders' => Order::query()->where('status', OrderStatus::Pending)->count(),
            'processing_orders' => Order::query()->whereIn('status', [OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Packed])->count(),
            'on_hold_orders' => Order::query()->where('status', OrderStatus::OnHold)->count(),
            'pending_reviews' => Review::query()->where('status', ReviewStatus::Pending)->count(),
            'unread_messages' => DB::table('contact_messages')->whereNull('deleted_at')->where('is_read', false)->count(),
            'new_business_applications' => DB::table('business_applications')->whereNull('deleted_at')->where('status', 'new')->count(),
            'out_of_stock' => ProductVariant::query()->where('is_active', true)->where('stock', '<=', 0)->count(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function recentOrders(int $limit = 8): array
    {
        return array_values(Order::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'number', 'contact_name', 'status', 'payment_status', 'grand_total', 'placed_at'])
            ->map(static fn (Order $order): array => [
                'id' => $order->id,
                'number' => $order->number,
                'customer' => $order->contact_name,
                'status' => $order->status->value,
                'payment_status' => $order->payment_status->value,
                'grand_total' => $order->grand_total,
                'placed_at' => $order->placed_at,
            ])->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function lowStock(int $limit = 8): array
    {
        $threshold = $this->settings->integer(SettingKey::LowStockThreshold);

        $variants = ProductVariant::query()
            ->where('is_active', true)
            ->whereRaw('stock <= coalesce(low_stock_threshold, ?)', [$threshold])
            ->whereIn('product_id', Product::query()->where('status', ProductStatus::Active)->select('id'))
            ->with('product:id,name')
            ->orderBy('stock')
            ->limit($limit)
            ->get(['id', 'product_id', 'sku', 'stock']);

        return array_values($variants->map(static fn (ProductVariant $variant): array => [
            'variant_id' => $variant->id,
            'product' => $variant->product?->name,
            'sku' => $variant->sku,
            'stock' => $variant->stock,
        ])->all());
    }

    /**
     * Orders that count as sales: placed in the range and not lost since.
     *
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
}
