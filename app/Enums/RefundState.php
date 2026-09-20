<?php

namespace App\Enums;

/**
 * How far a refund has got.
 *
 * SSLCommerz does not hand the money back at once: it accepts the request and
 * processes it, so a refund the shop has asked for is not yet a refund the
 * customer has received. The two are kept apart here rather than pretending
 * the money is already back.
 */
enum RefundState: string
{
    /** Written down, not yet sent - the gateway could not be reached. */
    case Requested = 'requested';

    /** The gateway has accepted it and is working on it. */
    case Processing = 'processing';

    case Completed = 'completed';
    case Failed = 'failed';
}
