<?php

namespace App\Enums;

/**
 * What a zone's delivery charge depends on.
 */
enum ShippingRateBasis: string
{
    /** One charge, whatever the order. */
    case Flat = 'flat';

    /** Bands of total weight in grams, optionally plus a rate per extra kg. */
    case Weight = 'weight';

    /** Bands of order value in poisha. */
    case OrderValue = 'order_value';
}
