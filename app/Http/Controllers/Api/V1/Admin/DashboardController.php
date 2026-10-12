<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Services\Analytics\Dashboard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The first screen staff see. Requires `dashboard.view`.
 *
 * `from` and `to` set the period; without them, the last thirty days. `limit`
 * (1-20, default 8) sets how many top products and top districts. Money is
 * in poisha, like everywhere else. Revenue excludes VAT - it was never the
 * shop's money - and leaves out orders that were cancelled, returned or
 * refunded.
 */
class DashboardController extends Controller
{
    public function __construct(protected Dashboard $dashboard) {}

    public function __invoke(Request $request): CatalogArrayResource
    {
        $to = $request->filled('to') ? Carbon::parse($request->string('to')->toString())->endOfDay() : Carbon::now()->endOfDay();
        $from = $request->filled('from')
            ? Carbon::parse($request->string('from')->toString())->startOfDay()
            : $to->copy()->subDays(29)->startOfDay();

        // A year of days on one chart is unreadable and slow to build; the
        // reports are where long periods belong.
        if ($from->diffInDays($to) > 365) {
            $from = $to->copy()->subDays(365)->startOfDay();
        }

        // How long the top-products and top-districts lists are.
        $limit = min(20, max(1, $request->integer('limit', 8)));

        return new CatalogArrayResource($this->dashboard->build($from, $to, $limit));
    }
}
