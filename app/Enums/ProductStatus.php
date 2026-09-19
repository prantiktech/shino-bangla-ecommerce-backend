<?php

namespace App\Enums;

/**
 * Whether a product is on sale.
 */
enum ProductStatus: string
{
    /** Being prepared; never shown in the shop. */
    case Draft = 'draft';

    /** On sale and visible in the shop. */
    case Active = 'active';

    /** Taken off the shop without being deleted - out of season, recalled. */
    case Hidden = 'hidden';
}
