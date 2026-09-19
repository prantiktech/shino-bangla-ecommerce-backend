<?php

namespace App\Enums;

/**
 * What kind of shopper an account belongs to.
 *
 * Only retail exists. Business accounts are planned for later and will be a
 * second case here, never a role: a business buyer is still a customer, just
 * one who may be priced differently once an administrator approves them.
 */
enum AccountType: string
{
    case Retail = 'retail';
}
