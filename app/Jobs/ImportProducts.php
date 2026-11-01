<?php

namespace App\Jobs;

use App\Enums\ActivityLogName;
use App\Models\ProductImport;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Catalog\Spreadsheet\ProductImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Spatie\Activitylog\Support\CauserResolver;

/**
 * Runs a product spreadsheet import in the background, so the upload
 * answers at once however large the file is. Progress and the rows refused
 * are on the ProductImport record.
 *
 * Every product it creates or changes is logged as the work of whoever
 * uploaded the file - a queued job has nobody signed in, so the log would
 * otherwise credit nobody - and the outcome is logged when it finishes.
 */
class ImportProducts implements ShouldQueue
{
    use Queueable;

    /** A large file can take a while; it is never worth retrying half-way. */
    public int $timeout = 1800;

    public int $tries = 1;

    public function __construct(public readonly ProductImport $import) {}

    public function handle(ProductImporter $importer, CauserResolver $causers, AuditLogger $audit): void
    {
        $uploader = $this->import->user_id === null ? null : User::query()->find($this->import->user_id);

        $causers->withCauser($uploader, fn () => $importer->run($this->import));

        $import = $this->import->refresh();

        $audit->record(
            ActivityLogName::Admin,
            'product_import_finished',
            "Import of {$import->original_name} {$import->status->value}: {$import->products_created} created, {$import->products_updated} updated, {$import->rows_failed} rows refused",
            subject: $import,
            properties: [
                'status' => $import->status->value,
                'products_created' => $import->products_created,
                'products_updated' => $import->products_updated,
                'rows_failed' => $import->rows_failed,
            ],
            causer: $uploader,
        );
    }
}
