<?php

namespace App\Services\Orders;

use App\Enums\ActivityLogName;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\StockMovementType;
use App\Events\OrderStatusChanged;
use App\Exceptions\InvalidOrderTransitionException;
use App\Models\Order;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\StockService;
use Illuminate\Support\Facades\DB;

/**
 * Moves an order from one status to the next.
 *
 * Every move goes through here, so the rules hold wherever it is triggered:
 * only the steps {@see OrderStatus::allowedNext()} allows, each one written
 * to the order's history, and the reserved stock put back exactly once when
 * an order is cancelled or returned.
 */
class OrderStatusService
{
    public function __construct(
        protected StockService $stock,
        protected AuditLogger $audit,
    ) {}

    /**
     * @throws InvalidOrderTransitionException
     */
    public function transition(Order $order, OrderStatus $to, ?User $actor = null, ?string $note = null): Order
    {
        $from = $order->status;

        if (! $from->canMoveTo($to)) {
            throw new InvalidOrderTransitionException($from, $to);
        }

        DB::transaction(function () use ($order, $from, $to, $actor, $note): void {
            // Locked so two people cannot move the same order at once, each
            // reading the status before the other writes it.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== $from) {
                throw new InvalidOrderTransitionException($locked->status, $to);
            }

            $order->forceFill(array_filter([
                'status' => $to,
                'confirmed_at' => $to === OrderStatus::Confirmed ? now() : null,
                'delivered_at' => $to === OrderStatus::Delivered ? now() : null,
                'cancelled_at' => $to === OrderStatus::Cancelled ? now() : null,
            ], static fn (mixed $value): bool => $value !== null))->save();

            if ($to->releasesStock()) {
                $this->releaseStock($order, $to, $actor);
            }

            $order->history()->create([
                'from_status' => $from,
                'to_status' => $to,
                'note' => $note,
                'user_id' => $actor?->id,
            ]);
        });

        $this->audit->record(
            $actor === null ? ActivityLogName::System : ActivityLogName::Admin,
            'order_status',
            "Order {$order->number}: {$from->value} to {$to->value}",
            subject: $order,
            changes: ['old' => ['status' => $from->value], 'attributes' => ['status' => $to->value]],
            properties: ['note' => $note],
            causer: $actor,
        );

        OrderStatusChanged::dispatch($order, $from, $to);

        return $order;
    }

    /**
     * Mark an order paid, or not. Paying for an order that is still waiting
     * confirms it: there is nothing left for the shop to check.
     */
    public function markPaid(Order $order, ?User $actor = null, ?string $note = null): Order
    {
        $order->forceFill(['payment_status' => PaymentStatus::Paid])->save();

        if ($order->status === OrderStatus::Pending) {
            $this->transition($order, OrderStatus::Confirmed, $actor, $note ?? 'Payment received');
        }

        return $order->refresh();
    }

    /**
     * Put an order's stock back, once and once only - `stock_released_at` is
     * what stops a cancel and a later return giving the shelf twice as much.
     */
    protected function releaseStock(Order $order, OrderStatus $to, ?User $actor): void
    {
        if ($order->stock_released_at !== null) {
            return;
        }

        $reserved = $order->reservedStock();

        if ($reserved !== []) {
            $this->stock->apply(
                $reserved,
                $to === OrderStatus::Returned ? StockMovementType::Return : StockMovementType::CancelRelease,
                $order,
                "Order {$order->number} {$to->value}",
                $actor,
            );
        }

        $order->forceFill(['stock_released_at' => now()])->save();
    }
}
