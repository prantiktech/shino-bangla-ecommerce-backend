<?php

namespace App\Services\Analytics;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * How many orders were placed in a period, where each has got to, whether it
 * has been paid, and what the period sold.
 *
 * Sales follow the dashboard's rule: cancelled, returned and refunded orders
 * are counted among the orders but not among the sales, because that money is
 * not the shop's. The amount is what customers were charged - goods, delivery
 * and VAT - so the average matches the order totals staff see on each order.
 *
 * One grouped query, whatever the period: every figure is added up from the
 * handful of status and payment status pairs it returns.
 */
class OrderSummary
{
    /**
     * @return array{
     *     range: array{from: string|null, to: string},
     *     total_orders: int,
     *     by_status: array<string, int>,
     *     by_payment_status: array<string, int>,
     *     sales: array{orders: int, amount: int, average: int},
     * }
     */
    public function build(?Carbon $from, Carbon $to): array
    {
        $rows = Order::query()
            ->when($from !== null, static fn ($query) => $query->where('placed_at', '>=', $from))
            ->where('placed_at', '<=', $to)
            ->toBase()
            ->select(['status', 'payment_status'])
            ->selectRaw('count(*) as orders, coalesce(sum(grand_total), 0) as amount')
            ->groupBy('status', 'payment_status')
            ->get();

        $byStatus = array_fill_keys(array_column(OrderStatus::cases(), 'value'), 0);
        $byPaymentStatus = array_fill_keys(array_column(PaymentStatus::cases(), 'value'), 0);
        $total = $soldOrders = $soldAmount = 0;

        foreach ($rows as $row) {
            $orders = (int) $row->orders;
            $status = OrderStatus::from((string) $row->status);

            $total += $orders;
            $byStatus[$status->value] += $orders;
            $byPaymentStatus[PaymentStatus::from((string) $row->payment_status)->value] += $orders;

            if ($status->countsAsSold()) {
                $soldOrders += $orders;
                $soldAmount += (int) $row->amount;
            }
        }

        return [
            'range' => ['from' => $from?->toDateString(), 'to' => $to->toDateString()],
            'total_orders' => $total,
            'by_status' => $byStatus,
            'by_payment_status' => $byPaymentStatus,
            'sales' => [
                'orders' => $soldOrders,
                'amount' => $soldAmount,
                'average' => $soldOrders === 0 ? 0 : intdiv($soldAmount, $soldOrders),
            ],
        ];
    }
}
