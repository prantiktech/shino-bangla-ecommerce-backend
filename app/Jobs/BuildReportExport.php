<?php

namespace App\Jobs;

use App\Models\ReportExport;
use App\Services\Reports\ReportExporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Builds a report file in the background, so asking for a year of sales
 * answers at once and the file appears when it is ready.
 */
class BuildReportExport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public readonly ReportExport $export) {}

    public function handle(ReportExporter $exporter): void
    {
        $exporter->run($this->export);
    }
}
