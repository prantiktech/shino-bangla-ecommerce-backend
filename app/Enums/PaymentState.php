<?php

namespace App\Enums;

/**
 * How one attempt at paying through the gateway ended.
 *
 * Kept apart from {@see PaymentStatus}, which says whether the *order* has
 * been paid for: an order can have three failed attempts and one that worked.
 */
enum PaymentState: string
{
    /** The shopper has been sent to the gateway and has not come back. */
    case Initiated = 'initiated';

    /** The gateway's own validation API confirms the money was taken. */
    case Validated = 'validated';

    /** The gateway says it did not go through. */
    case Failed = 'failed';

    /** The shopper pressed cancel on the payment page. */
    case Cancelled = 'cancelled';

    /**
     * Money arrived for an order that had already been given up on - the
     * shopper paid after the window closed, or after they cancelled.
     *
     * The order is deliberately not resurrected: its stock has gone back on
     * the shelf and may since have been sold. Staff see it and decide.
     */
    case ValidatedAfterCancel = 'validated_after_cancel';

    public function isSettled(): bool
    {
        return $this === self::Validated;
    }

    /** Whether staff need to look at this one by hand. */
    public function needsAttention(): bool
    {
        return $this === self::ValidatedAfterCancel;
    }
}
