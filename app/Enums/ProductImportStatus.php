<?php

namespace App\Enums;

enum ProductImportStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';

    /** Finished; some rows may still have been refused - see `errors`. */
    case Completed = 'completed';

    /** The file itself could not be read. */
    case Failed = 'failed';
}
