<?php

namespace App\Console\Commands;

use App\Models\ReportExport;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes report files once they have expired.
 *
 * These files hold every sale the shop has made. Keeping them around after
 * whoever asked for them has downloaded them is a risk with no upside.
 */
#[Signature('reports:prune-exports')]
#[Description('Delete report files that have passed their expiry')]
class PruneReportExports extends Command
{
    public function handle(): int
    {
        $removed = 0;

        ReportExport::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->chunkById(100, function (Collection $exports) use (&$removed): void {
                foreach ($exports as $export) {
                    /** @var ReportExport $export */
                    if ($export->disk !== null && $export->path !== null) {
                        Storage::disk($export->disk)->delete($export->path);
                    }

                    $export->delete();
                    $removed++;
                }
            });

        $this->components->info("Removed {$removed} expired report file(s).");

        return self::SUCCESS;
    }
}
