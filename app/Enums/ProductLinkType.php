<?php

namespace App\Enums;

/**
 * How one product is linked to another on its page.
 */
enum ProductLinkType: string
{
    /** Similar products: "you might also like". */
    case Related = 'related';

    /** Things bought alongside it: brackets for an extinguisher, nuts for a bolt. */
    case CrossSell = 'cross_sell';

    /** A better or bigger alternative to consider instead. */
    case Upsell = 'upsell';
}
