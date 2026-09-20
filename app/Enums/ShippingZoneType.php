<?php

namespace App\Enums;

/**
 * The kinds of delivery zone, as Bangladeshi stores usually divide them.
 */
enum ShippingZoneType: string
{
    case InsideCity = 'inside_city';
    case OutsideCity = 'outside_city';
    case Custom = 'custom';
}
