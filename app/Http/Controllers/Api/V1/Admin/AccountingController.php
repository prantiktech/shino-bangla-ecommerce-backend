<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AccountingBreakdownRequest;
use App\Http\Requests\Api\V1\Admin\AccountingCashRequest;
use App\Http\Requests\Api\V1\Admin\AccountingStockRequest;
use App\Http\Requests\Api\V1\Admin\AccountingSummaryRequest;
use App\Http\Requests\Api\V1\Admin\AccountingTimelineRequest;
use App\Http\Requests\Api\V1\Admin\ProfitAndLossRequest;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Services\Accounting\AccountingReport;
use App\Services\Accounting\Ledger;
use App\Services\Reports\ReportWriter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The accounting page: what the shop sold, what it cost, what it made, and
 * where the money is. Everything here needs `accounting.view`.
 *
 * Each part of the page has its own endpoint, so each loads - and changes
 * its filters - on its own. Every one takes the same period: a `preset`
 * (`today`, `this_month`...) or `from` and `to`, and the `basis` an order
 * counts as a sale on (`delivered`, the default, or `placed`). Money is in
 * poisha; see {@see Ledger} for what each figure means.
 */
class AccountingController extends Controller
{
    public function __construct(
        protected AccountingReport $report,
        protected Ledger $ledger,
        protected ReportWriter $writer,
    ) {}

    /**
     * The cards: sales, costs, profit, margins and averages, each with the
     * same-length period before for comparison.
     */
    public function summary(AccountingSummaryRequest $request): CatalogArrayResource
    {
        return new CatalogArrayResource($this->report->summary($request->period()));
    }

    /**
     * Chart points: revenue, cost, profit and expenses per day, week, month or
     * year, every bucket present even when empty.
     */
    public function timeline(AccountingTimelineRequest $request): CatalogArrayResource
    {
        return new CatalogArrayResource($this->report->timeline($request->period(), $request->grouping()));
    }

    /**
     * The period split by product, category, payment method, source,
     * district or expense category, largest first.
     */
    public function breakdown(AccountingBreakdownRequest $request): CatalogArrayResource
    {
        return new CatalogArrayResource($this->report->breakdown(
            $request->period(),
            $request->dimension(),
            $request->sort(),
            $request->limit(),
        ));
    }

    /**
     * Money collected and still owed on the period's sales, owed on every
     * order still in progress, and refunded.
     */
    public function cash(AccountingCashRequest $request): CatalogArrayResource
    {
        $period = $request->period();

        return new CatalogArrayResource(['period' => $period->toArray()] + $this->ledger->cash($period));
    }

    /**
     * Stock bought in the period, and the value of what is on the shelf now.
     */
    public function stock(AccountingStockRequest $request): CatalogArrayResource
    {
        $period = $request->period();

        return new CatalogArrayResource(['period' => $period->toArray()] + $this->ledger->stock($period));
    }

    /**
     * The profit and loss statement, as JSON - or, with `format`, as an
     * Excel, CSV or PDF file to download.
     */
    public function profitAndLoss(ProfitAndLossRequest $request): CatalogArrayResource|BinaryFileResponse
    {
        $period = $request->period();
        $statement = $this->report->profitAndLoss($period);
        $format = $request->fileFormat();

        if ($format === null) {
            return new CatalogArrayResource($statement);
        }

        $path = storage_path('app/private/profit-and-loss-'.Str::random(16).'.'.$format);

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        $this->writer->write($this->report->statementReport($statement), $format, $path);

        return response()
            ->download($path, "profit-and-loss-{$period->from->toDateString()}-to-{$period->to->toDateString()}.{$format}")
            ->deleteFileAfterSend();
    }
}
