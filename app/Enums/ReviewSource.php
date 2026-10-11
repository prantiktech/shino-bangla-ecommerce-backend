<?php

namespace App\Enums;

/**
 * Where a review came from.
 *
 * Kept for the shop's own records only: the storefront shows both kinds the
 * same way (owner's decision, 2026-10-11).
 */
enum ReviewSource: string
{
    /** Written by a signed-in customer on the storefront. */
    case Customer = 'customer';

    /** Entered by staff in the back office, under a name they typed. */
    case Store = 'store';
}
