<?php

namespace App\Enums;

/**
 * What staff decided about a phone number or address.
 */
enum ContactRuleKind: string
{
    /** May not place orders at all. */
    case Blocked = 'blocked';

    /**
     * Let through the duplicate-order and delivery-history checks. Phone
     * numbers only: an address is shared by too many people to vouch for.
     */
    case Trusted = 'trusted';
}
