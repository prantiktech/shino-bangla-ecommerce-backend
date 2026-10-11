<?php

namespace App\Enums;

/**
 * Where an order has got to, and where it may go next.
 *
 * The allowed moves are declared here rather than checked ad hoc, so an order
 * cannot skip from Pending to Delivered, come back from Refunded, or take any
 * other path nobody thought about. Each move also names the permission it
 * needs: packing an order is a different job from refunding one.
 */
enum OrderStatus: string
{
    /** Placed, waiting for the shop: cash orders are confirmed by phone. */
    case Pending = 'pending';

    /** Accepted by the shop, or paid for online. */
    case Confirmed = 'confirmed';

    case Processing = 'processing';
    case Packed = 'packed';

    /**
     * Paused by the shop before it ships - waiting on the customer, a supplier
     * or a check. It comes off hold back to the step it was held at, or is
     * cancelled; see {@see \App\Models\Order::allowedNextStatuses()}.
     */
    case OnHold = 'on_hold';

    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Cancelled = 'cancelled';

    /** Came back from the customer. */
    case Returned = 'returned';

    /** The money has gone back. */
    case Refunded = 'refunded';

    /**
     * Where this status may go next.
     *
     * For OnHold this is every step an order can be held at, since the status
     * alone does not say which one it came from. Use
     * {@see \App\Models\Order::allowedNextStatuses()} for a real order.
     *
     * @return list<self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Confirmed, self::OnHold, self::Cancelled],
            self::Confirmed => [self::Processing, self::OnHold, self::Cancelled],
            self::Processing => [self::Packed, self::OnHold, self::Cancelled],
            self::Packed => [self::Shipped, self::OnHold, self::Cancelled],
            self::OnHold => [...self::holdable(), self::Cancelled],
            self::Shipped => [self::Delivered, self::Returned],
            self::Delivered => [self::Returned],
            self::Returned, self::Cancelled => [self::Refunded],
            self::Refunded => [],
        };
    }

    public function canMoveTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    /**
     * The steps an order can be put on hold at: anything before it ships.
     * Once the courier has it, the shop can no longer pause it.
     *
     * @return list<self>
     */
    public static function holdable(): array
    {
        return [self::Pending, self::Confirmed, self::Processing, self::Packed];
    }

    /**
     * The permission needed to move an order into this status.
     */
    public function permission(): PermissionName
    {
        return match ($this) {
            self::Cancelled => PermissionName::OrdersCancel,
            self::Returned, self::Refunded => PermissionName::OrdersRefund,
            self::Packed, self::Shipped, self::Delivered => PermissionName::OrdersFulfil,
            default => PermissionName::OrdersUpdate,
        };
    }

    /**
     * Whether reaching this status puts the reserved stock back on the shelf.
     */
    public function releasesStock(): bool
    {
        return in_array($this, [self::Cancelled, self::Returned], true);
    }

    /**
     * Whether the customer may still cancel the order themselves. Once the
     * shop has started packing it, they have to ask.
     */
    public function isCustomerCancellable(): bool
    {
        return in_array($this, [self::Pending, self::Confirmed], true);
    }

    /**
     * Nothing further happens to an order in this state.
     */
    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Refunded], true);
    }

    /**
     * Whether an order in this status counts as revenue.
     */
    public function countsAsSold(): bool
    {
        return ! in_array($this, [self::Cancelled, self::Returned, self::Refunded], true);
    }
}
