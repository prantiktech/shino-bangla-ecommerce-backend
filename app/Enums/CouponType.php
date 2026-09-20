<?php

namespace App\Enums;

/**
 * How a coupon works out its discount. A percentage's `value` is in basis
 * points (1000 = 10%); a fixed amount's is in poisha.
 */
enum CouponType: string
{
    case Percentage = 'percent';
    case FixedAmount = 'fixed';
}
