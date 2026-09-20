<?php

namespace App\Enums;

/**
 * Why a variant's stock changed.
 */
enum StockMovementType: string
{
    /** Stock a variant was created with. */
    case Initial = 'initial';

    /** Received from a supplier. */
    case Purchase = 'purchase';

    /** Corrected by staff: a count, damage, a mistake. */
    case Adjustment = 'adjustment';

    /** Set by a spreadsheet import or a bulk stock update. */
    case Import = 'import';

    /** Reserved by an order when it was placed. */
    case Sale = 'sale';

    /** Given back when an order was cancelled. */
    case CancelRelease = 'cancel_release';

    /** Returned by a customer and put back on the shelf. */
    case Return = 'return';

    /** Whether this change can take stock below zero. Only a sale can refuse. */
    public function adds(): bool
    {
        return in_array($this, [self::Purchase, self::CancelRelease, self::Return], true);
    }
}
