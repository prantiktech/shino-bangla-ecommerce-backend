<?php

namespace App\Enums;

enum CartStatus: string
{
    case Active = 'active';

    /** A guest cart that has been folded into a customer's own. */
    case Merged = 'merged';

    /** Checked out. */
    case Converted = 'converted';

    /** Left untouched long enough to be cleaned up. */
    case Abandoned = 'abandoned';
}
