<?php

namespace App\Services\Pricing;

use App\Enums\CacheNamespace;
use App\Models\FlashSale;
use App\Services\Cache\CacheVersion;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The prices flash sales are setting right now, as one small map.
 *
 * Cached only until the next sale starts or ends, so a sale begins and ends
 * on time without anything having to clear the cache. Where two sales cover
 * the same variant, the lower price wins.
 */
class FlashSaleIndex
{
    /**
     * Memoised for the request: a product list asks once per card.
     *
     * @var array<int, int>|null
     */
    protected ?array $prices = null;

    public function __construct(protected CacheVersion $versions) {}

    /**
     * @return array<int, int> variant id => sale price in poisha
     */
    public function activePrices(): array
    {
        if ($this->prices !== null) {
            return $this->prices;
        }

        $key = $this->versions->key('flash-sale-prices', CacheNamespace::Catalog);

        /** @var array<int, int>|null $cached */
        $cached = Cache::get($key);

        if ($cached !== null) {
            return $this->prices = $cached;
        }

        // Worked out only on a miss: finding when the cache should expire is
        // itself a query, and must not run on every lookup.
        $prices = $this->load();
        Cache::put($key, $prices, $this->until());

        return $this->prices = $prices;
    }

    /**
     * @return array<int, int>
     */
    protected function load(): array
    {
        $rows = DB::table('flash_sale_items')
            ->join('flash_sales', 'flash_sales.id', '=', 'flash_sale_items.flash_sale_id')
            ->whereNull('flash_sales.deleted_at')
            ->where('flash_sales.is_active', true)
            ->where('flash_sales.starts_at', '<=', now())
            ->where('flash_sales.ends_at', '>', now())
            ->groupBy('flash_sale_items.product_variant_id')
            ->selectRaw('flash_sale_items.product_variant_id as variant_id, min(flash_sale_items.sale_price) as price')
            ->get();

        $prices = [];

        foreach ($rows as $row) {
            $prices[(int) $row->variant_id] = (int) $row->price;
        }

        return $prices;
    }

    /**
     * Until the next sale starts or the running ones end, and at most an hour
     * so a clock that drifts cannot hold a stale price for long.
     */
    protected function until(): DateTimeInterface
    {
        $next = FlashSale::query()
            ->where('is_active', true)
            ->where(static fn ($query) => $query->where('starts_at', '>', now())->orWhere('ends_at', '>', now()))
            ->toBase()
            ->selectRaw('min(case when starts_at > ? then starts_at else ends_at end) as boundary', [now()])
            ->value('boundary');

        $boundary = $next === null ? null : \Illuminate\Support\Carbon::parse($next);

        return $boundary !== null && $boundary->isBefore(now()->addHour()) ? $boundary : now()->addHour();
    }
}
