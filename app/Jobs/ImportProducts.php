<?php

namespace App\Jobs;

use App\Models\ProductImport;
use App\Services\Catalog\Spreadsheet\ProductImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs a product spreadsheet import in the background, so the upload
 * answers at once however large the file is. Progress and the rows refused
 * are on the ProductImport record.
 */
class ImportProducts implements ShouldQueue
{
    use Queueable;

    /** A large file can take a while; it is never worth retrying half-way. */
    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public readonly ProductImport $import) {}

    public function handle(ProductImporter $importer): void
    {
        $importer->run($this->import);
    }
}
