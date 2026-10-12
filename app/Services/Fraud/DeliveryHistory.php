<?php

namespace App\Services\Fraud;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * How a mobile number's orders at this shop have ended.
 *
 * Only finished parcels judge a customer: **delivered** counts for them,
 * **returned** - a parcel refused at the door comes back as returned - counts
 * against. Orders still on their way have not ended yet, and an order
 * cancelled before it shipped was never refused, so neither counts. A
 * refunded order counts as returned only if it came back first.
 */
class DeliveryHistory
{
    /**
     * @return array{orders: int, delivered: int, returned: int, cancelled: int, in_progress: int, finished: int, success_rate: int|null}
     */
    public function forPhone(string $phone): array
    {
        $returned = static fn (QueryBuilder $query) => $query
            ->select(DB::raw(1))
            ->from('order_status_histories')
            ->whereColumn('order_status_histories.order_id', 'orders.id')
            ->where('order_status_histories.to_status', OrderStatus::Returned->value);

        $rows = Order::query()
            ->where('contact_phone', $phone)
            ->toBase()
            ->selectRaw('count(*) as orders')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as delivered', [OrderStatus::Delivered->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as cancelled', [OrderStatus::Cancelled->value])
            ->selectRaw('sum(case when status in (?, ?) then 1 else 0 end) as returned_or_refunded', [OrderStatus::Returned->value, OrderStatus::Refunded->value])
            ->first();

        $returnedCount = Order::query()
            ->where('contact_phone', $phone)
            ->whereIn('status', [OrderStatus::Returned, OrderStatus::Refunded])
            ->whereExists($returned)
            ->count();

        $orders = (int) ($rows->orders ?? 0);
        $delivered = (int) ($rows->delivered ?? 0);
        $cancelled = (int) ($rows->cancelled ?? 0);
        // A refund after a cancellation is neither delivered nor returned.
        $refundedAfterCancel = (int) ($rows->returned_or_refunded ?? 0) - $returnedCount;
        $finished = $delivered + $returnedCount;

        return [
            'orders' => $orders,
            'delivered' => $delivered,
            'returned' => $returnedCount,
            'cancelled' => $cancelled + $refundedAfterCancel,
            'in_progress' => $orders - $finished - $cancelled - $refundedAfterCancel,
            'finished' => $finished,
            'success_rate' => $finished === 0 ? null : intdiv($delivered * 100, $finished),
        ];
    }
}
