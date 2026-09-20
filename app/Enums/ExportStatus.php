<?php

namespace App\Enums;

/**
 * How far a requested report file has got.
 */
enum ExportStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Ready = 'ready';
    case Failed = 'failed';
}
