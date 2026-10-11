<?php

namespace App\Enums;

/**
 * Where a parcel is, in the shop's own words.
 *
 * Every courier has its own list of statuses - Pathao alone has nineteen. The
 * courier's word is kept alongside as it was sent; this is what the shop acts
 * on, and only the finished states move the order.
 */
enum ShipmentState: string
{
    /** Booked; the courier has not collected it yet. */
    case Booked = 'booked';

    case InTransit = 'in_transit';
    case Delivered = 'delivered';

    /** Delivered, but the customer kept only some of it. */
    case PartlyDelivered = 'partly_delivered';

    /** Not delivered, and on its way back or back already. */
    case Returned = 'returned';

    /** Called off by the courier before it was ever collected. */
    case Cancelled = 'cancelled';

    /**
     * Nothing more will happen to the parcel, so there is no point asking the
     * courier about it again.
     */
    public function isFinished(): bool
    {
        return in_array($this, [self::Delivered, self::PartlyDelivered, self::Returned, self::Cancelled], true);
    }
}
