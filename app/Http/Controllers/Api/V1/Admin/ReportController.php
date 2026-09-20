<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ExportStatus;
use App\Enums\ReportType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreReportExportRequest;
use App\Http\Resources\Api\V1\Admin\ReportExportResource;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Jobs\BuildReportExport;
use App\Models\ReportExport;
use App\Services\Reports\ReportBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shop's reports. Reading needs `reports.view`; taking one away as a file
 * needs `reports.export`.
 *
 * Every report is built from the figures the orders themselves recorded - the
 * price, VAT rate and cost at the time - so last month's numbers do not move
 * when a price changes today.
 */
class ReportController extends Controller
{
    public function __construct(protected ReportBuilder $reports) {}

    /**
     * The reports that can be asked for.
     */
    public function types(): CatalogArrayResource
    {
        return new CatalogArrayResource(array_map(static fn (ReportType $type): array => [
            'type' => $type->value,
            'label' => $type->label(),
            'dated' => $type->isDated(),
        ], ReportType::cases()));
    }

    /**
     * One report as JSON: `columns`, `rows` and `totals`, so the frontend can
     * render any of them with one table component.
     */
    public function show(Request $request, string $type): CatalogArrayResource
    {
        $report = ReportType::tryFrom($type) ?? throw new NotFoundHttpException('There is no such report.');

        [$from, $to] = $this->range($request);

        /** @var array<string, mixed> $filters */
        $filters = $request->only(['status']);

        return new CatalogArrayResource($this->reports->build($report, $from, $to, $filters));
    }

    /**
     * Files already asked for, newest first.
     */
    public function exports(Request $request): AnonymousResourceCollection
    {
        $exports = ReportExport::query()
            ->with('requestedBy:id,name')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return ReportExportResource::collection($exports);
    }

    /**
     * Ask for a report as a file. The work is queued; poll the returned id
     * until its status is `ready`, then download it.
     */
    public function export(StoreReportExportRequest $request, string $type): JsonResponse
    {
        $report = ReportType::tryFrom($type) ?? throw new NotFoundHttpException('There is no such report.');

        [$from, $to] = $this->range($request);

        $export = new ReportExport;
        $export->forceFill([
            'type' => $report->value,
            'format' => $request->string('format', 'xlsx')->toString(),
            'filters' => [
                'from' => $from->toDateTimeString(),
                'to' => $to->toDateTimeString(),
                'status' => $request->filled('status') ? $request->string('status')->toString() : null,
            ],
            'user_id' => $this->authenticatedUser($request)->id,
        ])->save();

        BuildReportExport::dispatch($export);

        return ReportExportResource::make($export)->response()->setStatusCode(Response::HTTP_ACCEPTED);
    }

    /**
     * Download a file that is ready. Requires `reports.export`.
     */
    public function download(ReportExport $reportExport): StreamedResponse
    {
        if (! $reportExport->isDownloadable()) {
            throw new NotFoundHttpException(
                $reportExport->status === ExportStatus::Ready
                    ? 'That file has expired. Ask for the report again.'
                    : 'That file is not ready yet.',
            );
        }

        $name = $reportExport->type.'-report-'.$reportExport->created_at?->format('Y-m-d').'.'.$reportExport->format;

        return Storage::disk((string) $reportExport->disk)->download((string) $reportExport->path, $name);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function range(Request $request): array
    {
        $to = $request->filled('to')
            ? Carbon::parse($request->string('to')->toString())->endOfDay()
            : Carbon::now()->endOfDay();

        $from = $request->filled('from')
            ? Carbon::parse($request->string('from')->toString())->startOfDay()
            : $to->copy()->subDays(29)->startOfDay();

        return [$from, $to];
    }
}
