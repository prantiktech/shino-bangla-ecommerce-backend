<?php

namespace App\Services\Analytics;

use App\Models\Product;
use App\Models\ProductViewDay;
use App\Models\VisitorDay;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Counts visits without recording visitors.
 *
 * The shop wants to know how many people came today and which products they
 * looked at. It does not need to know who they were, and storing that would
 * make the database a liability - so a visitor is reduced to an HMAC of their
 * address, their browser's user agent and **the date**. The date in the hash
 * is what matters: the same person tomorrow hashes to something unrelated, so
 * nobody can be followed from one day to the next, and no hash can be turned
 * back into an address.
 *
 * Both counters are upserts on a unique key, so a visitor who refreshes twenty
 * times is one visitor with twenty views.
 */
class VisitorCounter
{
    /**
     * Record a visit, and the product looked at if there was one.
     */
    public function record(Request $request, ?Product $product = null): void
    {
        $today = Carbon::now()->toDateString();

        $this->countVisitor($this->hash($request, $today), $today);

        if ($product !== null) {
            $this->countProductView($product->id, $today);
        }
    }

    /**
     * How many different people came on each day of a range.
     *
     * @return array<string, int> date => visitors
     */
    public function dailyVisitors(Carbon $from, Carbon $to): array
    {
        $rows = VisitorDay::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->selectRaw('date, count(*) as visitors')
            ->groupBy('date')
            ->pluck('visitors', 'date');

        $counts = [];

        foreach ($rows as $date => $visitors) {
            $counts[(string) $date] = (int) $visitors;
        }

        return $counts;
    }

    public function visitorsBetween(Carbon $from, Carbon $to): int
    {
        return VisitorDay::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->count();
    }

    /**
     * The most looked at products over a range.
     *
     * @return array<int, int> product id => views
     */
    public function topProducts(Carbon $from, Carbon $to, int $limit = 10): array
    {
        $rows = ProductViewDay::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->selectRaw('product_id, sum(views) as total')
            ->groupBy('product_id')
            ->orderByDesc('total')
            ->limit($limit)
            ->pluck('total', 'product_id');

        $views = [];

        foreach ($rows as $productId => $total) {
            $views[(int) $productId] = (int) $total;
        }

        return $views;
    }

    protected function countVisitor(string $hash, string $date): void
    {
        // upsert rather than firstOrCreate: two requests from the same person
        // arriving together would both find nothing and both try to insert.
        DB::table('visitor_days')->upsert(
            [['date' => $date, 'visitor_hash' => $hash, 'views' => 1, 'created_at' => now()]],
            ['date', 'visitor_hash'],
            ['views' => DB::raw('views + 1')],
        );
    }

    protected function countProductView(int $productId, string $date): void
    {
        DB::table('product_view_days')->upsert(
            [['product_id' => $productId, 'date' => $date, 'views' => 1]],
            ['product_id', 'date'],
            ['views' => DB::raw('views + 1')],
        );
    }

    /**
     * One day's identifier for one visitor. Not reversible, and not the same
     * tomorrow.
     */
    protected function hash(Request $request, string $date): string
    {
        return hash_hmac(
            'sha256',
            implode('|', [$request->ip() ?? '', $request->userAgent() ?? '', $date]),
            (string) config('app.key'),
        );
    }
}
