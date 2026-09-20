<?php

namespace App\Services\Storefront;

use App\Enums\BannerType;
use App\Enums\CacheNamespace;
use App\Enums\HomeSectionType;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\HomeSection;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\User;
use App\Services\Cache\CacheVersion;
use App\Services\Catalog\CatalogIndex;
use App\Services\Catalog\ProductCatalog;
use App\Services\Pricing\FlashSaleIndex;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Builds the shop's front page: one endpoint, one cached document.
 *
 * The home page is the most requested page there is, and it draws on almost
 * everything - banners, categories, several product rows, reviews - so it is
 * assembled once and cached whole. What is cached is the *shape*: which
 * sections, in what order, with which product ids. Prices and stock are laid
 * over it fresh on every request, because a cached price is a wrong price the
 * moment a flash sale starts.
 *
 * All the product ids across every section are turned into cards in one
 * query, so a page with six product rows costs the same as a page with one.
 *
 * The cache is invalidated whenever a section, banner or product changes, and
 * additionally expires at the next moment anything on the page is scheduled to
 * start or stop - so a banner set to appear at midnight appears at midnight.
 */
class HomePageBuilder
{
    /** Never cached longer than this, whatever the schedules say. */
    protected const int MAX_TTL = 900;

    public function __construct(
        protected CatalogIndex $index,
        protected ProductCatalog $catalog,
        protected CacheVersion $versions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(?User $customer = null): array
    {
        $key = $this->versions->key('home', CacheNamespace::Storefront, CacheNamespace::Catalog, CacheNamespace::Content);

        /** @var array<string, mixed>|null $document */
        $document = Cache::get($key);

        if ($document === null) {
            // The TTL costs a query of its own, so it is only worked out when
            // the page is actually being rebuilt.
            $document = $this->document();
            Cache::put($key, $document, $this->until());
        }

        return $this->withLivePrices($document, $customer);
    }

    /**
     * The page's shape: everything except prices and stock.
     *
     * @return array<string, mixed>
     */
    protected function document(): array
    {
        $sections = [];

        foreach (HomeSection::query()->live()->with('items')->get() as $section) {
            $built = $this->section($section);

            // A section with nothing in it is left off rather than rendered
            // as an empty row with a heading.
            if ($built !== null) {
                $sections[] = $built;
            }
        }

        return ['sections' => $sections, 'generated_at' => now()->toAtomString()];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function section(HomeSection $section): ?array
    {
        $base = [
            'id' => $section->id,
            'type' => $section->type->value,
            'title' => $section->heading(),
            'subtitle' => $section->subtitle,
        ];

        $contents = match ($section->type) {
            HomeSectionType::Slider => ['banners' => $this->banners(BannerType::Slider, $section)],
            HomeSectionType::OfferBanners => ['banners' => $this->banners(BannerType::Offer, $section)],
            HomeSectionType::Categories => ['categories' => $this->categories($section)],
            HomeSectionType::Brands => ['brands' => $this->brands($section)],
            HomeSectionType::FeaturedReviews => ['reviews' => $this->reviews($section)],
            HomeSectionType::Newsletter => [],
            default => ['product_ids' => $this->productIds($section)],
        };

        if ($this->isEmpty($section, $contents)) {
            return null;
        }

        return $base + $contents;
    }

    /**
     * Which products a section shows, as ids - the cards themselves are built
     * fresh, so nothing priced is cached here.
     *
     * @return list<int>
     */
    protected function productIds(HomeSection $section): array
    {
        $limit = $section->limit();

        if ($section->type === HomeSectionType::Custom) {
            // Hand-picked, in the owner's order, minus anything that has since
            // been hidden or deleted.
            $picked = $section->items
                ->where('item_type', (new Product)->getMorphClass())
                ->pluck('item_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            return array_slice($this->catalog->visibleAmong($picked), 0, $limit);
        }

        $query = $this->catalog->visible();

        if ($section->type === HomeSectionType::Category) {
            $categoryId = $section->setting('category_id');

            if (! is_numeric($categoryId)) {
                return [];
            }

            $query->whereIn('category_id', $this->index->descendantIds((int) $categoryId));
        }

        $flag = $section->type->productFlag();

        if ($flag !== null) {
            $query->where($flag, true);
        }

        if ($section->type === HomeSectionType::FlashSale) {
            $query->whereIn('id', $this->flashSaleProductIds());
        }

        $this->sort($query, $section);

        return array_values($query->limit($limit)->pluck('id')->map(static fn ($id): int => (int) $id)->all());
    }

    /**
     * @param  Builder<Product>  $query
     */
    protected function sort(Builder $query, HomeSection $section): void
    {
        $mode = $section->setting('mode', 'latest');

        match ($mode) {
            'best_selling' => $query->orderByDesc('sold_count'),
            'popular' => $query->orderByDesc('view_count'),
            'discounted' => $query->orderByDesc('rating_avg'),
            'rating' => $query->orderByDesc('rating_avg'),
            default => $query->orderByDesc('published_at'),
        };

        $query->orderByDesc('id');
    }

    /**
     * Products with something in a running flash sale.
     *
     * @return list<int>
     */
    protected function flashSaleProductIds(): array
    {
        return array_values(Product::query()
            ->whereIn('id', ProductVariant::query()
                ->whereIn('id', array_keys(app(FlashSaleIndex::class)->activePrices()))
                ->select('product_id'))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function banners(BannerType $type, HomeSection $section): array
    {
        $picked = $section->items
            ->where('item_type', (new Banner)->getMorphClass())
            ->pluck('item_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $banners = Banner::query()
            ->live()
            ->where('type', $type)
            ->when($picked !== [], static fn (Builder $query) => $query->whereIn('id', $picked))
            ->with(['image', 'mobileImage'])
            ->orderBy('position')
            ->orderBy('id')
            ->limit($section->limit(10))
            ->get();

        return array_values($banners->map(static fn (Banner $banner): array => [
            'id' => $banner->id,
            'title' => $banner->title,
            'subtitle' => $banner->subtitle,
            'button_label' => $banner->button_label,
            'link_url' => $banner->link_url,
            'image' => $banner->image?->url,
            'mobile_image' => $banner->mobileImage->url ?? $banner->image?->url,
        ])->all());
    }

    /**
     * Categories the owner picked, in their order; otherwise the top level.
     *
     * @return list<array<string, mixed>>
     */
    protected function categories(HomeSection $section): array
    {
        $tree = $this->index->categories();
        $picked = $section->items
            ->where('item_type', (new Category)->getMorphClass())
            ->pluck('item_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $chosen = $picked !== []
            ? array_values(array_filter(array_map(static fn (int $id): mixed => $tree[$id] ?? null, $picked)))
            : array_values(array_filter($tree, static fn (array $category): bool => $category['parent_id'] === null));

        return array_map(static fn (array $category): array => [
            'id' => $category['id'],
            'name' => $category['name'],
            'slug' => $category['slug'],
            'icon' => $category['icon'] ?? null,
            'product_count' => $category['product_count'] ?? 0,
        ], array_slice($chosen, 0, $section->limit(12)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function brands(HomeSection $section): array
    {
        $brands = $this->index->brands();
        $picked = $section->items
            ->where('item_type', (new Brand)->getMorphClass())
            ->pluck('item_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $chosen = $picked !== []
            ? array_values(array_filter(array_map(static fn (int $id): mixed => $brands[$id] ?? null, $picked)))
            : array_values($brands);

        return array_slice($chosen, 0, $section->limit(12));
    }

    /**
     * Reviews the shop has chosen to show off, newest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function reviews(HomeSection $section): array
    {
        $reviews = Review::query()
            ->visible()
            ->where('is_featured', true)
            ->with(['author:id,name', 'product:id,name,slug'])
            ->orderByDesc('approved_at')
            ->orderByDesc('id')
            ->limit($section->limit(6))
            ->get();

        return array_values($reviews->map(static fn (Review $review): array => [
            'id' => $review->id,
            'rating' => $review->rating,
            'comment' => $review->comment,
            'author' => $review->author?->name,
            'product' => $review->product === null ? null : [
                'name' => $review->product->name,
                'slug' => $review->product->slug,
            ],
            'created_at' => $review->created_at?->toAtomString(),
        ])->all());
    }

    /**
     * Turn every section's product ids into cards, in one query for the whole
     * page, with prices and stock as they are right now.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    protected function withLivePrices(array $document, ?User $customer): array
    {
        /** @var list<array<string, mixed>> $sections */
        $sections = $document['sections'] ?? [];
        $ids = [];

        foreach ($sections as $section) {
            foreach ($section['product_ids'] ?? [] as $id) {
                $ids[(int) $id] = true;
            }
        }

        $cards = $this->catalog->cards(array_keys($ids))->keyBy('id');

        foreach ($sections as $index => $section) {
            if (! isset($section['product_ids'])) {
                continue;
            }

            $sections[$index]['products'] = array_values(array_filter(array_map(
                static fn (int $id): ?Product => $cards->get($id),
                array_map('intval', $section['product_ids']),
            )));

            unset($sections[$index]['product_ids']);
        }

        // A section whose every product has just sold out or been hidden is
        // dropped, rather than showing a heading with nothing under it.
        $document['sections'] = array_values(array_filter(
            $sections,
            static fn (array $section): bool => ! array_key_exists('products', $section) || $section['products'] !== [],
        ));

        return $document;
    }

    /**
     * @param  array<string, mixed>  $contents
     */
    protected function isEmpty(HomeSection $section, array $contents): bool
    {
        if ($section->type === HomeSectionType::Newsletter) {
            return false;
        }

        foreach ($contents as $value) {
            if (is_array($value) && $value !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * When the cached page stops being right: the next banner or section due
     * to start or finish, capped so nothing can go stale for long.
     */
    protected function until(): Carbon
    {
        $cap = now()->addSeconds(self::MAX_TTL);

        $boundaries = array_filter([
            $this->nextBoundary('banners'),
            $this->nextBoundary('home_sections'),
        ]);

        $next = $boundaries === [] ? null : min($boundaries);

        return $next !== null && $next->isBefore($cap) ? $next : $cap;
    }

    protected function nextBoundary(string $table): ?Carbon
    {
        $value = DB::table($table)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->where(static fn ($query) => $query->where('starts_at', '>', now())->orWhere('ends_at', '>', now()))
            ->selectRaw('min(case when starts_at > ? then starts_at else ends_at end) as boundary', [now()])
            ->value('boundary');

        return $value === null ? null : Carbon::parse($value);
    }
}
