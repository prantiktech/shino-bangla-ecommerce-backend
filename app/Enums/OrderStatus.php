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
     * @return list<self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::Pending => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Processing, self::Cancelled],
            self::Processing => [self::Packed, self::Cancelled],
            self::Packed => [self::Shipped, self::Cancelled],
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
