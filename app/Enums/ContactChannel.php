<?php

namespace App\Enums;

/**
 * The two ways a shopper can be reached, and so identified: an email address
 * or a mobile number.
 */
enum ContactChannel: string
{
    case Email = 'email';
    case Phone = 'phone';
}
