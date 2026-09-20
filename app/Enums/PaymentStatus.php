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
}
