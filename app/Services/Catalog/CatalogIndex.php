<?php

namespace App\Services\Catalog;

use App\Enums\CacheNamespace;
use App\Enums\ProductStatus;
use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Services\Cache\CacheVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The shape of the storefront catalogue - which categories and brands are
 * visible, how they nest, how many products each holds - built once and
 * cached until the back office changes something.
 *
 * A category is visible only if it and every category above it is active,
 * so switching off "Fire Safety" hides everything filed beneath it.
 */
class CatalogIndex
{
    public function __construct(protected CacheVersion $versions) {}

    /**
     * Visible categories keyed by id, in tree order, each with its
     * `product_count` (its own products plus those in subcategories).
     *
     * @return array<int, array{id: int, parent_id: int|null, depth: int, name: string, slug: string, description: string|null, seo_title: string|null, seo_description: string|null, seo_keywords: string|null, icon: array<string, mixed>|null, banner: array<string, mixed>|null, product_count: int, children: list<int>}>
     */
    public function categories(): array
    {
        /** @var array<int, array{id: int, parent_id: int|null, depth: int, name: string, slug: string, description: string|null, seo_title: string|null, seo_description: string|null, seo_keywords: string|null, icon: array<string, mixed>|null, banner: array<string, mixed>|null, product_count: int, children: list<int>}> */
        return Cache::remember(
            $this->versions->key('catalog-categories', CacheNamespace::Catalog),
            now()->addDay(),
            fn (): array => $this->buildCategories(),
        );
    }

    /**
     * The visible category tree, nested, for menus.
     *
     * @return list<array<string, mixed>>
     */
    public function tree(): array
    {
        $categories = $this->categories();

        $node = function (int $id) use (&$node, $categories): array {
            $category = $categories[$id];

            return [
                'id' => $category['id'],
                'name' => $category['name'],
                'slug' => $category['slug'],
                'icon' => $category['icon'],
                'product_count' => $category['product_count'],
                'children' => array_map($node, $category['children']),
            ];
        };

        $roots = array_filter($categories, static fn (array $category): bool => $category['parent_id'] === null);

        return array_values(array_map(static fn (array $root): array => $node($root['id']), $roots));
    }

    /**
     * A visible category by slug, or null.
     *
     * @return array<string, mixed>|null
     */
    public function categoryBySlug(string $slug): ?array
    {
        foreach ($this->categories() as $category) {
            if ($category['slug'] === $slug) {
                return $category;
            }
        }

        return null;
    }

    /**
     * The category and every visible category below it.
     *
     * @return list<int>
     */
    public function descendantIds(int $categoryId): array
    {
        $categories = $this->categories();

        if (! isset($categories[$categoryId])) {
            return [];
        }

        $ids = [];
        $stack = [$categoryId];

        while ($stack !== []) {
            $id = array_pop($stack);
            $ids[] = $id;
            array_push($stack, ...$categories[$id]['children']);
        }

        return $ids;
    }

    /**
     * From the top level down to the category itself, for a breadcrumb.
     *
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function breadcrumbs(int $categoryId): array
    {
        $categories = $this->categories();
        $trail = [];

        for ($id = $categoryId; $id !== null && isset($categories[$id]); $id = $categories[$id]['parent_id']) {
            array_unshift($trail, [
                'id' => $categories[$id]['id'],
                'name' => $categories[$id]['name'],
                'slug' => $categories[$id]['slug'],
            ]);
        }

        return $trail;
    }

    /**
     * @return list<int>
     */
    public function visibleCategoryIds(): array
    {
        return array_keys($this->categories());
    }

    /**
     * Active brands in display order, with their logo and product count.
     *
     * @return array<int, array{id: int, name: string, slug: string, description: string|null, seo_title: string|null, seo_description: string|null, seo_keywords: string|null, logo: array<string, mixed>|null, banner: array<string, mixed>|null, product_count: int}>
     */
    public function brands(): array
    {
        /** @var array<int, array{id: int, name: string, slug: string, description: string|null, seo_title: string|null, seo_description: string|null, seo_keywords: string|null, logo: array<string, mixed>|null, banner: array<string, mixed>|null, product_count: int}> */
        return Cache::remember(
            $this->versions->key('catalog-brands', CacheNamespace::Catalog),
            now()->addDay(),
            fn (): array => $this->buildBrands(),
        );
    }

    /**
     * Brands that are switched off; their products are hidden too.
     *
     * @return list<int>
     */
    public function hiddenBrandIds(): array
    {
        /** @var list<int> */
        return Cache::remember(
            $this->versions->key('catalog-hidden-brands', CacheNamespace::Catalog),
            now()->addDay(),
            static fn (): array => Brand::query()->where('is_active', false)->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
        );
    }

    /**
     * How many shown products each visible category lists, its subcategories
     * included.
     *
     * A product counts in its main category and in every "Also show in"
     * category, and in all of their parents - but only once per category: one
     * linked to both "Fire safety" and its child "Extinguishers" adds one to
     * "Fire safety", not two. Visibility still follows the main category, as
     * on the listing itself.
     *
     * @param  array<int, Category>  $visible  visible categories by id, in tree order
     * @return array<int, int>
     */
    protected function productTotals(array $visible): array
    {
        /** @var array<int, int> $main product id => main category id */
        $main = Product::query()
            ->where('status', ProductStatus::Active)
            ->whereIn('category_id', array_keys($visible))
            // `NOT IN` is never true for NULL, so unbranded products need their own branch.
            ->where(static fn ($query) => $query
                ->whereNull('brand_id')
                ->orWhereNotIn('brand_id', Brand::query()->where('is_active', false)->select('id')))
            ->toBase()
            ->pluck('category_id', 'id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $placed = [];

        foreach ($main as $productId => $categoryId) {
            $placed[$productId] = [$categoryId];
        }

        $links = DB::table('category_product')
            ->whereIn('category_id', array_keys($visible))
            ->get(['product_id', 'category_id']);

        foreach ($links as $link) {
            if (isset($placed[(int) $link->product_id])) {
                $placed[(int) $link->product_id][] = (int) $link->category_id;
            }
        }

        $totals = [];

        foreach ($placed as $categoryIds) {
            $reached = [];

            foreach ($categoryIds as $id) {
                // Walk up to the root, stopping at a category already counted
                // for this product: everything above it is counted too.
                for (; $id !== null && isset($visible[$id]) && ! isset($reached[$id]); $id = $visible[$id]->parent_id) {
                    $reached[$id] = true;
                }
            }

            foreach (array_keys($reached) as $id) {
                $totals[$id] = ($totals[$id] ?? 0) + 1;
            }
        }

        return $totals;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildCategories(): array
    {
        $all = Category::tree()->withDepth()->defaultOrder()->with(['icon', 'banner'])->get();
        $visible = [];
        $children = [];

        foreach ($all as $category) {
            /** @var Category $category */
            $parentVisible = $category->parent_id === null || isset($visible[$category->parent_id]);

            if (! $category->is_active || ! $parentVisible) {
                continue;
            }

            $visible[$category->id] = $category;

            if ($category->parent_id !== null) {
                $children[$category->parent_id][] = $category->id;
            }
        }

        $totals = $this->productTotals($visible);

        $image = static fn (?Media $media): ?array => $media === null ? null : (new ImageResource($media))->resolve();
        $index = [];

        foreach ($visible as $id => $category) {
            $index[$id] = [
                'id' => $id,
                'parent_id' => $category->parent_id,
                'depth' => (int) $category->getAttribute('depth'),
                'name' => $category->name,
                'slug' => $category->slug,
                'description' => $category->description,
                'seo_title' => $category->seo_title,
                'seo_description' => $category->seo_description,
                'seo_keywords' => $category->seo_keywords,
                'icon' => $image($category->icon),
                'banner' => $image($category->banner),
                'product_count' => $totals[$id] ?? 0,
                'children' => $children[$id] ?? [],
            ];
        }

        return $index;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildBrands(): array
    {
        $counts = Product::query()
            ->where('status', ProductStatus::Active)
            ->whereIn('category_id', $this->visibleCategoryIds())
            ->whereNotNull('brand_id')
            ->toBase()
            ->selectRaw('brand_id, count(*) as aggregate')
            ->groupBy('brand_id')
            ->pluck('aggregate', 'brand_id');

        $brands = [];

        foreach (Brand::query()->where('is_active', true)->with(['logo', 'banner'])->orderBy('sort_order')->orderBy('name')->get() as $brand) {
            $brands[$brand->id] = [
                'id' => $brand->id,
                'name' => $brand->name,
                'slug' => $brand->slug,
                'description' => $brand->description,
                'seo_title' => $brand->seo_title,
                'seo_description' => $brand->seo_description,
                'seo_keywords' => $brand->seo_keywords,
                'logo' => $brand->logo === null ? null : (new ImageResource($brand->logo))->resolve(),
                'banner' => $brand->banner === null ? null : (new ImageResource($brand->banner))->resolve(),
                'product_count' => (int) ($counts[$brand->id] ?? 0),
            ];
        }

        return $brands;
    }
}
