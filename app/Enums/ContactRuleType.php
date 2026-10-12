<?php

namespace App\Enums;

/**
 * What a contact rule matches: a mobile number or an IP address.
 */
enum ContactRuleType: string
{
    case Phone = 'phone';
    case Ip = 'ip';
}
