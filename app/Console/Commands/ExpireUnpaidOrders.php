<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Services\Orders\OrderStatusService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

/**
 * Cancels online orders that were never paid for, and puts their stock back.
 *
 * An order placed through a gateway holds its stock from the moment it is
 * placed. If the shopper closes the payment page, nothing ever comes back to
 * say so - so without this the last one on the shelf would stay unsellable
 * for good.
 *
 * Cash and bank-transfer orders are left alone: they are not waiting on a
 * gateway, and staff decide when to give up on them.
 */
#[Signature('orders:expire-unpaid')]
#[Description('Cancel unpaid online orders whose payment window has passed')]
class ExpireUnpaidOrders extends Command
{
    public function handle(OrderStatusService $statuses): int
    {
        $expired = 0;

        Order::query()
            ->where('status', OrderStatus::Pending)
            ->where('payment_status', PaymentStatus::Pending)
            ->whereNotNull('payment_expires_at')
            ->where('payment_expires_at', '<', now())
            ->with('items')
            ->chunkById(100, function (Collection $orders) use ($statuses, &$expired): void {
                foreach ($orders as $order) {
                    /** @var Order $order */
                    $statuses->transition($order, OrderStatus::Cancelled, null, 'Payment was not completed in time');
                    $expired++;
                }
            });

        $this->components->info("Cancelled {$expired} unpaid order(s).");

        return self::SUCCESS;
    }
}
