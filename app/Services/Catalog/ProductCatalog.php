<?php

namespace App\Services\Catalog;

use App\Enums\CacheNamespace;
use App\Enums\ProductStatus;
use App\Models\Product;
use App\Services\Cache\CacheVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The products a shopper can see, filtered, sorted and paged.
 *
 * A product is visible when it is active, its category (and every category
 * above it) is active, and its brand, if it has one, is active.
 *
 * Which products make up a page is cached for a couple of minutes per set of
 * filters; the products themselves - and above all their prices and stock -
 * are always read fresh.
 */
class ProductCatalog
{
    /**
     * Seconds a page's product ids stay cached. Any catalogue edit replaces
     * them sooner.
     */
    protected const int PAGE_TTL = 120;

    /**
     * Variant columns a product card needs, and no more.
     *
     * @var list<string>
     */
    public const array CARD_VARIANT_COLUMNS = [
        'id', 'product_id', 'is_default', 'price', 'discount_price', 'stock',
        'min_order_qty', 'max_order_qty', 'is_active', 'position',
    ];

    public function __construct(
        protected CatalogIndex $index,
        protected ProductSearch $search,
        protected CacheVersion $versions,
    ) {}

    /**
     * @return Builder<Product>
     */
    public function visible(): Builder
    {
        $hiddenBrands = $this->index->hiddenBrandIds();

        return Product::query()
            ->where('status', ProductStatus::Active)
            ->whereIn('category_id', $this->index->visibleCategoryIds())
            ->when($hiddenBrands !== [], static fn (Builder $query) => $query->where(
                static fn (Builder $query) => $query->whereNull('brand_id')->orWhereNotIn('brand_id', $hiddenBrands),
            ));
    }

    /**
     * The visible products matching the filters, and the full-text
     * expression used, if any, for ordering by relevance.
     *
     * @return array{0: Builder<Product>, 1: string|null}
     */
    public function filtered(ProductFilters $filters): array
    {
        $query = $this->visible();
        $expression = null;

        if ($filters->category !== null) {
            $category = $this->index->categoryBySlug($filters->category);
            $category === null
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('category_id', $this->index->descendantIds((int) $category['id']));
        }

        if ($filters->brands !== []) {
            $brandIds = collect($this->index->brands())
                ->filter(static fn (array $brand): bool => in_array($brand['slug'], $filters->brands, true))
                ->keys()
                ->all();

            $query->whereIn('brand_id', $brandIds);
        }

        $query->when($filters->priceMin !== null, fn (Builder $query) => $query->where('min_price', '>=', $filters->priceMin));
        $query->when($filters->priceMax !== null, fn (Builder $query) => $query->where('min_price', '<=', $filters->priceMax));
        $query->when($filters->ratingMin !== null, fn (Builder $query) => $query->where('rating_avg', '>=', $filters->ratingMin));
        $query->when($filters->inStockOnly, static fn (Builder $query) => $query->where('in_stock', true));

        foreach ($filters->options as $typeId => $values) {
            $query->whereIn('id', $this->variantsWithOption($typeId, $values));
        }

        match ($filters->flag) {
            'featured' => $query->where('is_featured', true),
            'trending' => $query->where('is_trending', true),
            'new_arrival' => $query->where('is_new_arrival', true),
            'best_seller' => $query->where('is_best_seller', true),
            'on_sale' => $query->whereIn('id', $this->liveVariants()->whereNotNull('discount_price')->select('product_id')),
            default => null,
        };

        if ($filters->query !== null) {
            $expression = $this->search->apply($query, $filters->query);
        }

        return [$query, $expression];
    }

    /**
     * One page of product cards, with the variants needed to price them.
     *
     * @return LengthAwarePaginator<int, Product>
     */
    public function page(ProductFilters $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $key = $this->versions->key("catalog-page:{$filters->cacheKey()}:{$page}:{$perPage}", CacheNamespace::Catalog);

        /** @var array{ids: list<int>, total: int} $result */
        $result = Cache::remember($key, self::PAGE_TTL, function () use ($filters, $page, $perPage): array {
            [$query, $expression] = $this->filtered($filters);

            $total = (clone $query)->count();
            $this->sort($query, $filters->sort, $expression);

            return [
                'total' => $total,
                'ids' => $query->forPage($page, $perPage)->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
            ];
        });

        return new LengthAwarePaginator($this->cards($result['ids']), $result['total'], $perPage, $page);
    }

    /**
     * Of these products, the ones still on sale, in the order given.
     *
     * Lists built from ids a customer collected earlier - a wishlist, what
     * they viewed - must not show products since hidden or deleted.
     *
     * @param  array<int>  $ids
     * @return list<int>
     */
    public function visibleAmong(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $visible = $this->visible()->whereIn('id', $ids)->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        return array_values(array_filter($ids, static fn (int $id): bool => in_array($id, $visible, true)));
    }

    /**
     * Products by id, in that order, loaded for display as cards.
     *
     * @param  array<int>  $ids
     * @return Collection<int, Product>
     */
    public function cards(array $ids): Collection
    {
        $ids = array_values($ids);

        if ($ids === []) {
            return new Collection;
        }

        $products = Product::query()
            ->whereIn('id', $ids)
            ->with([
                'mainImage',
                'brand:id,name,slug',
                'variants' => static fn ($query) => $query->where('is_active', true)->select(self::CARD_VARIANT_COLUMNS),
            ])
            ->get()
            ->keyBy('id');

        return new Collection(array_values(array_filter(array_map(
            static fn (int $id): ?Product => $products->get($id),
            $ids,
        ))));
    }

    /**
     * @param  Builder<Product>  $query
     */
    public function sort(Builder $query, string $sort, ?string $expression): void
    {
        match ($sort) {
            'relevance' => $expression !== null
                ? $query->orderByRaw('MATCH(search_text) AGAINST (? IN BOOLEAN MODE) DESC', [$expression])->orderByDesc('sold_count')
                : $query->orderByDesc('sold_count'),
            'price_asc' => $query->orderBy('min_price'),
            'price_desc' => $query->orderByDesc('min_price'),
            'popular' => $query->orderByDesc('view_count'),
            'best_selling' => $query->orderByDesc('sold_count'),
            'rating' => $query->orderByDesc('rating_avg')->orderByDesc('rating_count'),
            'name' => $query->orderBy('name'),
            default => $query->orderByDesc('published_at'),
        };

        $query->orderByDesc('id');
    }

    /**
     * Active variants that are not deleted.
     */
    public function liveVariants(): QueryBuilder
    {
        return DB::table('product_variants')->where('is_active', true)->whereNull('deleted_at');
    }

    /**
     * Products with an active variant in one of these values of this option.
     *
     * @param  list<string>  $values
     */
    protected function variantsWithOption(int $typeId, array $values): QueryBuilder
    {
        return DB::table('product_variants as pv')
            ->join('variant_option_values as vov', 'vov.product_variant_id', '=', 'pv.id')
            ->join('product_option_values as pov', 'pov.id', '=', 'vov.product_option_value_id')
            ->where('pov.option_type_id', $typeId)
            ->whereIn('pov.normalized', $values)
            ->where('pv.is_active', true)
            ->whereNull('pv.deleted_at')
            ->select('pv.product_id');
    }
}
