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
use App\Services\Money\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Moves an order from one status to the next, and changes whether it is paid.
 *
 * Every move goes through here, so the rules hold wherever it is triggered:
 * only the steps {@see OrderStatus::allowedNext()} allows, each one written
 * to the order's history, and the reserved stock put back exactly once when
 * an order is cancelled or returned.
 *
 * Every change to an order's payment status goes through here too, so each
 * one - by staff, by the gateway, by a refund - lands in the activity log.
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
        $allowed = $order->allowedNextStatuses();

        if (! in_array($to, $allowed, true)) {
            throw new InvalidOrderTransitionException($from, $to, $allowed);
        }

        DB::transaction(function () use ($order, $from, $to, $actor, $note): void {
            // Locked so two people cannot move the same order at once, each
            // reading the status before the other writes it.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== $from) {
                throw new InvalidOrderTransitionException($locked->status, $to);
            }

            $order->forceFill([...array_filter([
                'status' => $to,
                // Kept from the first time: coming back off hold is not
                // being confirmed again.
                'confirmed_at' => $to === OrderStatus::Confirmed && $order->confirmed_at === null ? now() : null,
                'delivered_at' => $to === OrderStatus::Delivered ? now() : null,
                'cancelled_at' => $to === OrderStatus::Cancelled ? now() : null,
            ], static fn (mixed $value): bool => $value !== null), ...$this->handledFields($order, $actor)])->save();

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
            $this->logFor($order, $actor),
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
     * Mark an order paid. Paying for an order that is still waiting confirms
     * it: there is nothing left for the shop to check.
     */
    public function markPaid(Order $order, ?User $actor = null, ?string $note = null): Order
    {
        $this->changePaymentStatus($order, PaymentStatus::Paid, $actor, $note);

        return $this->confirmIfWaiting($order, $actor, $note ?? 'Payment received');
    }

    /**
     * Record that part of an order has been paid - `$amount` is everything
     * received so far, in poisha, not just the latest instalment. Like a full
     * payment, it confirms an order that is still waiting: taking money up
     * front is how the shop makes sure an order is real.
     */
    public function markPartiallyPaid(Order $order, int $amount, ?User $actor = null, ?string $note = null): Order
    {
        $this->changePaymentStatus($order, PaymentStatus::PartiallyPaid, $actor, $note, $amount);

        return $this->confirmIfWaiting($order, $actor, $note ?? 'Partial payment received');
    }

    /**
     * Set an order's payment status, and log who changed it from what to what.
     *
     * Staff may set any status at any time - including back to unpaid after a
     * payment recorded by mistake - so nothing is refused here. Setting the
     * status and amount it already has changes nothing and logs nothing.
     *
     * `amount_paid` follows the status: the whole total once paid, nothing
     * while unpaid, pending or failed, and `$amount` when partially paid - the
     * one status that needs it. A refund leaves it alone.
     *
     * @throws InvalidArgumentException when a partial amount is missing, or is
     *                                  not more than nothing and less than the total
     */
    public function changePaymentStatus(Order $order, PaymentStatus $to, ?User $actor = null, ?string $note = null, ?int $amount = null): Order
    {
        $change = DB::transaction(function () use ($order, $to, $amount, $actor): ?array {
            // Locked so the gateway confirming a payment and somebody editing
            // the order at the same moment cannot each overwrite the other.
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $locked->payment_status;
            $paidBefore = $locked->amount_paid;
            $paidAfter = $to === PaymentStatus::PartiallyPaid
                ? $this->partialAmount($locked, $amount)
                : $to->settledAmount($locked->grand_total) ?? $paidBefore;

            if ($from === $to && $paidBefore === $paidAfter) {
                return null;
            }

            $order->forceFill(['payment_status' => $to, 'amount_paid' => $paidAfter, ...$this->handledFields($order, $actor)])->save();

            return ['status' => $from, 'paid' => $paidBefore];
        });

        if ($change === null) {
            return $order;
        }

        /** @var PaymentStatus $from */
        $from = $change['status'];
        $paid = $to === PaymentStatus::PartiallyPaid ? ' (৳'.Money::toTaka($order->amount_paid).' paid)' : '';
        $old = ['payment_status' => $from->value];
        $new = ['payment_status' => $to->value];

        // The amount is logged only when it moved, so a refund or a failed
        // attempt reads the way it always has.
        if ($change['paid'] !== $order->amount_paid) {
            $old['amount_paid'] = $change['paid'];
            $new['amount_paid'] = $order->amount_paid;
        }

        $this->audit->record(
            $this->logFor($order, $actor),
            'payment_status',
            "Order {$order->number}: payment {$from->value} to {$to->value}{$paid}",
            subject: $order,
            changes: ['old' => $old, 'attributes' => $new],
            properties: ['note' => $note],
            causer: $actor,
        );

        return $order;
    }

    /**
     * Who last handled the order, for the orders list: set when a member of
     * staff makes the change, never by the customer on their own order or by
     * the system (the gateway, the courier, an expiry).
     *
     * @return array{handled_by?: int, handled_at?: \Illuminate\Support\Carbon}
     */
    protected function handledFields(Order $order, ?User $actor): array
    {
        if ($actor === null || $actor->id === $order->user_id) {
            return [];
        }

        return ['handled_by' => $actor->id, 'handled_at' => now()];
    }

    /**
     * An order that is still waiting is confirmed once money has come in.
     */
    protected function confirmIfWaiting(Order $order, ?User $actor, string $note): Order
    {
        if ($order->status === OrderStatus::Pending) {
            $this->transition($order, OrderStatus::Confirmed, $actor, $note);
        }

        return $order->refresh();
    }

    /**
     * A partial payment is something, and less than everything - all of it is
     * simply paid.
     *
     * @throws InvalidArgumentException
     */
    protected function partialAmount(Order $order, ?int $amount): int
    {
        if ($amount === null || $amount < 1 || $amount >= $order->grand_total) {
            throw new InvalidArgumentException("A partial payment on order {$order->number} must be more than 0 and less than {$order->grand_total} poisha.");
        }

        return $amount;
    }

    /**
     * Which stream a change belongs in: the application's own, the customer's
     * on their own order, or otherwise the back office's.
     */
    protected function logFor(Order $order, ?User $actor): ActivityLogName
    {
        return match (true) {
            $actor === null => ActivityLogName::System,
            $order->user_id !== null && $actor->id === $order->user_id => ActivityLogName::Account,
            default => ActivityLogName::Admin,
        };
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
