<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Enums\ProductLinkType;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Http\Resources\Api\V1\Catalog\ProductCardResource;
use App\Http\Resources\Api\V1\ImageResource;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\CatalogIndex;
use App\Services\Catalog\ProductCatalog;
use App\Services\Catalog\ProductFacets;
use App\Services\Catalog\ProductFilters;
use App\Services\Catalog\ProductPage;
use App\Services\Catalog\ProductSearch;
use App\Services\Pricing\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shop's products: lists with filters, the filter counts, product pages,
 * related products and live search suggestions.
 *
 * Prices are in poisha and do not include VAT, which is added at checkout.
 */
class ProductController extends Controller
{
    protected const int MAX_PER_PAGE = 48;

    public function __construct(protected ProductCatalog $catalog) {}

    /**
     * List products.
     *
     * Filters, all optional and combinable:
     * - `category` (slug; includes subcategories)
     * - `brand` (slug; repeat or comma-separate for several)
     * - `price_min`, `price_max` (poisha)
     * - `option[{option type id}][]` (e.g. `option[3][]=5kg`; values as the facets return them)
     * - `rating_min` (0-5)
     * - `in_stock=1`
     * - `flag` (`featured`, `trending`, `new_arrival`, `best_seller`, `on_sale`)
     * - `q` (search, Bangla or English)
     *
     * `sort`: `newest` (default), `relevance` (default when searching),
     * `price_asc`, `price_desc`, `popular`, `best_selling`, `rating`, `name`.
     * `per_page` up to 48.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 24), 1), self::MAX_PER_PAGE);
        $page = max($request->integer('page', 1), 1);

        $products = $this->catalog->page(ProductFilters::fromRequest($request), $page, $perPage)
            ->withPath($request->url())
            ->appends($request->query());

        return ProductCardResource::collection($products);
    }

    /**
     * Counts for the filter sidebar, for the same filters as the list: brands,
     * price range, option values (sizes), ratings and how many are in stock.
     */
    public function facets(Request $request, ProductFacets $facets): CatalogArrayResource
    {
        return new CatalogArrayResource($facets->for(ProductFilters::fromRequest($request)));
    }

    /**
     * A product page: everything it shows, with each variant's price, stock
     * and order limits for this shopper.
     */
    public function show(Request $request, string $slug, ProductPage $pages): CatalogArrayResource
    {
        $user = $request->user();
        $page = $pages->forSlug($slug, $user instanceof User ? $user : null) ?? throw new NotFoundHttpException;

        return new CatalogArrayResource($page);
    }

    /**
     * Products linked to this one, as cards: `type=related` (default),
     * `cross_sell` or `upsell`. With no hand-picked related products, the
     * newest from the same category are offered instead.
     */
    public function related(Request $request, string $slug): AnonymousResourceCollection
    {
        $product = $this->catalog->visible()->where('slug', $slug)->first(['id', 'category_id'])
            ?? throw new NotFoundHttpException;

        $type = ProductLinkType::tryFrom($request->string('type')->toString()) ?? ProductLinkType::Related;

        $ids = $this->catalog->visible()
            ->join('product_links', 'product_links.linked_product_id', '=', 'products.id')
            ->where('product_links.product_id', $product->id)
            ->where('product_links.type', $type->value)
            ->orderBy('product_links.position')
            ->limit(12)
            ->pluck('products.id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        if ($ids === [] && $type === ProductLinkType::Related) {
            $ids = $this->catalog->visible()
                ->where('category_id', $product->category_id)
                ->whereKeyNot($product->id)
                ->orderByDesc('published_at')
                ->limit(8)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();
        }

        return ProductCardResource::collection($this->catalog->cards($ids));
    }

    /**
     * Live search: as the shopper types (from two characters), the best
     * matching products, categories and brands.
     */
    public function suggest(Request $request, ProductSearch $search, CatalogIndex $index, PricingService $pricing): JsonResponse
    {
        $term = trim($request->string('q')->toString());

        if (mb_strlen($term) < 2) {
            return response()->json(['data' => ['products' => [], 'categories' => [], 'brands' => []]]);
        }

        $query = $this->catalog->visible();
        $expression = $search->apply($query, $term);
        $this->catalog->sort($query, 'relevance', $expression);

        $products = $this->catalog->cards($query->limit(8)->pluck('id')->map(static fn ($id): int => (int) $id)->all());
        $user = $request->user();
        $matches = static fn (string $name): bool => mb_stripos($name, $term) !== false;

        return response()->json(['data' => [
            'products' => $products->map(static function (Product $product) use ($pricing, $user): array {
                $range = $pricing->range($user instanceof User ? $user : null, $product->variants);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'image' => $product->mainImage === null ? null : (new ImageResource($product->mainImage))->resolve(),
                    'price' => $range['min']->unitPrice ?? null,
                ];
            })->values()->all(),
            'categories' => collect($index->categories())
                ->filter(static fn (array $category): bool => $matches($category['name']))
                ->take(4)
                ->map(static fn (array $category): array => ['name' => $category['name'], 'slug' => $category['slug']])
                ->values()
                ->all(),
            'brands' => collect($index->brands())
                ->filter(static fn (array $brand): bool => $matches($brand['name']))
                ->take(4)
                ->map(static fn (array $brand): array => ['name' => $brand['name'], 'slug' => $brand['slug']])
                ->values()
                ->all(),
        ]]);
    }
}
