<?php

namespace App\Enums;

/**
 * Where staff have got to with a business application. Approving one is only
 * a label for now: business accounts and prices are not built yet.
 */
enum BusinessApplicationStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /**
     * Still being dealt with, so a second application from the same number
     * would only be a duplicate.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::New, self::Contacted], true);
    }
}
