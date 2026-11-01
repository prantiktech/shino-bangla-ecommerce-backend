<?php

namespace App\Enums;

/**
 * Where a cart or Buy Now form that never became an order has got to.
 *
 * `open` is waiting for a call, `contacted` has had one. `converted` is set
 * only by the customer placing the order, never by staff.
 */
enum IncompleteOrderStatus: string
{
    case Open = 'open';
    case Contacted = 'contacted';
    case Converted = 'converted';

    /**
     * Still a sale to be made, so the customer's next change updates it
     * rather than starting another.
     */
    public function isOpen(): bool
    {
        return $this !== self::Converted;
    }

    /**
     * What staff may set by hand.
     *
     * @return list<self>
     */
    public static function settable(): array
    {
        return [self::Open, self::Contacted];
    }
}
