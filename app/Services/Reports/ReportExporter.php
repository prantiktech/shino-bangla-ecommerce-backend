<?php

namespace App\Services\Reports;

use App\Enums\ExportStatus;
use App\Enums\ReportType;
use App\Models\ReportExport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds the file behind a requested report.
 *
 * Kept off the public disk: a spreadsheet of every sale the shop has made is
 * downloaded through an endpoint that checks who is asking, not from a URL
 * anybody could guess. The file is deleted after a week by
 * `reports:prune-exports`.
 */
class ReportExporter
{
    protected const string DISK = 'local';

    protected const int TTL_DAYS = 7;

    public function __construct(
        protected ReportBuilder $reports,
        protected ReportWriter $writer,
    ) {}

    public function run(ReportExport $export): void
    {
        $export->forceFill(['status' => ExportStatus::Running])->save();

        try {
            $type = ReportType::from($export->type);
            $filters = $export->filters ?? [];

            $report = $this->reports->build(
                $type,
                $this->date($filters['from'] ?? null, Carbon::now()->subMonth()->startOfDay()),
                $this->date($filters['to'] ?? null, Carbon::now()->endOfDay()),
                is_array($filters) ? $filters : [],
                $export->includesProfit(),
            );

            $path = 'reports/'.$export->id.'-'.Str::random(16).'.'.$export->format;
            $full = Storage::disk(self::DISK)->path($path);

            Storage::disk(self::DISK)->makeDirectory('reports');

            $rows = $this->writer->write($report, $export->format, $full);

            $export->forceFill([
                'status' => ExportStatus::Ready,
                'disk' => self::DISK,
                'path' => $path,
                'row_count' => $rows,
                'size_bytes' => Storage::disk(self::DISK)->size($path),
                'completed_at' => now(),
                'expires_at' => now()->addDays(self::TTL_DAYS),
            ])->save();
        } catch (Throwable $exception) {
            // The failure belongs on the row, where the person who asked for
            // the file will look, not only in a log they cannot read.
            $export->forceFill([
                'status' => ExportStatus::Failed,
                'error' => Str::limit($exception->getMessage(), 490),
            ])->save();

            Log::error('Report export failed', ['export' => $export->id, 'error' => $exception->getMessage()]);
        }
    }

    protected function date(mixed $value, Carbon $default): Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value) : $default;
    }
}
