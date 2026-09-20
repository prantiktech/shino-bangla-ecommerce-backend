<?php

namespace App\Services\Reviews;

use App\Enums\CacheNamespace;
use App\Models\Product;
use App\Models\Review;
use App\Services\Cache\CacheVersion;
use Illuminate\Support\Facades\DB;

/**
 * Keeps each product's star rating in step with the reviews behind it.
 *
 * The average is stored on the product rather than worked out on the fly,
 * because the product list sorts and filters by it across ten thousand rows.
 * It counts only reviews the shop is actually showing, so approving, hiding or
 * deleting one moves the number.
 */
class RatingAggregator
{
    public function __construct(protected CacheVersion $versions) {}

    /**
     * Recount one product's reviews.
     */
    public function refresh(int $productId): void
    {
        $summary = Review::query()
            ->visible()
            ->where('product_id', $productId)
            ->toBase()
            ->selectRaw('count(*) as total, coalesce(avg(rating), 0) as average')
            ->first();

        // Written by query rather than through the model: this runs after
        // every moderation, and going through Product would fire its observer
        // and throw away the whole catalogue cache for a changed average.
        Product::query()->whereKey($productId)->toBase()->update([
            'rating_count' => (int) ($summary->total ?? 0),
            'rating_avg' => round((float) ($summary->average ?? 0), 2),
        ]);

        // The product page and the home page both quote ratings, so they do
        // need to be rebuilt - but only those.
        $this->versions->bump(CacheNamespace::Catalog, CacheNamespace::Storefront);
    }

    /**
     * Recount every product, for a repair after a bulk change.
     */
    public function refreshAll(): int
    {
        $ids = Review::query()->visible()->toBase()->distinct()->pluck('product_id');
        $touched = 0;

        DB::transaction(function () use ($ids, &$touched): void {
            // Products whose last visible review has just gone need zeroing,
            // so start from a clean slate rather than only touching products
            // that still have reviews.
            Product::query()->toBase()->update(['rating_count' => 0, 'rating_avg' => 0]);

            foreach ($ids as $id) {
                $this->refresh((int) $id);
                $touched++;
            }
        });

        return $touched;
    }
}
