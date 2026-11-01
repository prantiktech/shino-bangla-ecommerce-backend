<?php

namespace App\Enums;

/**
 * Whether an order has been paid for. Kept apart from the order's status: a
 * cash order is delivered before it is paid, and an online order is paid
 * before it is packed.
 */
enum PaymentStatus: string
{
    /** Nothing is expected yet - cash on delivery, or a bank transfer to come. */
    case Unpaid = 'unpaid';

    /** The customer was sent to the payment gateway and has not come back. */
    case Pending = 'pending';

    case Paid = 'paid';
    case Failed = 'failed';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';

    /**
     * Part of the money is in - staff took it up front, often to confirm the
     * order - and the rest is still due. The order's `amount_paid` says how much.
     */
    case PartiallyPaid = 'partially_paid';

    public function label(): string
    {
        return match ($this) {
            self::Unpaid => 'Unpaid',
            self::Pending => 'Pending',
            self::Paid => 'Paid',
            self::Failed => 'Failed',
            self::PartiallyRefunded => 'Partially refunded',
            self::Refunded => 'Refunded',
            self::PartiallyPaid => 'Partially paid',
        };
    }

    /**
     * How much of an order this status means has been paid, when the status
     * alone settles it: all of it, or none. Null when it does not - a partial
     * payment carries its own amount, and a refund leaves what was paid alone.
     */
    public function settledAmount(int $grandTotal): ?int
    {
        return match ($this) {
            self::Paid => $grandTotal,
            self::Unpaid, self::Pending, self::Failed => 0,
            self::PartiallyPaid, self::PartiallyRefunded, self::Refunded => null,
        };
    }
}
