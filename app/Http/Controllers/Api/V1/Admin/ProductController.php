<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ProductLinkType;
use App\Enums\ProductStatus;
use App\Enums\SettingKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreProductRequest;
use App\Http\Requests\Api\V1\Admin\SyncProductLinksRequest;
use App\Http\Requests\Api\V1\Admin\UpdateProductRequest;
use App\Http\Requests\Api\V1\Admin\UpdateProductStatusRequest;
use App\Http\Resources\Api\V1\Admin\ProductListResource;
use App\Http\Resources\Api\V1\Admin\ProductResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductWriter;
use App\Services\Catalog\SearchTextBuilder;
use App\Services\Settings\SettingsRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Products, as the back office manages them - drafts and hidden ones
 * included, cost prices shown.
 */
class ProductController extends Controller
{
    /**
     * Relations the edit screen needs.
     *
     * @var list<string>
     */
    protected const array DETAIL = [
        'brand', 'category', 'additionalCategories', 'shippingCharges.zone', 'tags', 'option.optionType', 'options.optionType', 'options.values.image', 'variants.optionValues', 'variants.image',
        'mainImage', 'gallery', 'links',
    ];

    public function __construct(protected ProductWriter $writer) {}

    /**
     * List products. Requires `products.view`.
     *
     * Filters: `q` (name, SKU, brand, tag), `status`, `brand_id`,
     * `category_id` (includes its subcategories), `stock` (`in`, `out` or
     * `low`), `flag` (`featured`, `trending`, `new_arrival`, `best_seller`).
     * `sort`: `newest` (default), `oldest`, `name`, `price_asc`,
     * `price_desc`, `best_selling`.
     */
    public function index(Request $request, SettingsRepository $settings): AnonymousResourceCollection
    {
        $query = Product::query()
            ->with(['brand:id,name', 'category:id,name', 'mainImage', 'defaultVariant:id,product_id,sku'])
            ->withCount(['variants', 'additionalCategories'])
            ->withSum('variants', 'stock');

        if ($request->filled('q')) {
            $term = SearchTextBuilder::normalize($request->string('q')->toString());
            $query->where('search_text', 'like', '%'.addcslashes($term, '%_\\').'%');
        }

        $status = ProductStatus::tryFrom($request->string('status')->toString());
        $query->when($status !== null, fn (Builder $query) => $query->where('status', $status));

        $query->when($request->filled('brand_id'), fn (Builder $query) => $query->where('brand_id', $request->integer('brand_id')));

        if ($request->filled('category_id')) {
            $query->listedIn(Category::selfAndDescendantIds($request->integer('category_id')));
        }

        match ($request->string('stock')->toString()) {
            'in' => $query->where('in_stock', true),
            'out' => $query->where('in_stock', false),
            'low' => $query->whereIn('id', ProductVariant::query()
                ->select('product_id')
                ->where('is_active', true)
                ->where('stock', '>', 0)
                ->whereRaw('stock <= coalesce(low_stock_threshold, ?)', [$settings->integer(SettingKey::LowStockThreshold)])),
            default => null,
        };

        $flag = match ($request->string('flag')->toString()) {
            'featured' => 'is_featured',
            'trending' => 'is_trending',
            'new_arrival' => 'is_new_arrival',
            'best_seller' => 'is_best_seller',
            default => null,
        };
        if ($flag !== null) {
            $query->where($flag, true);
        }

        match ($request->string('sort')->toString()) {
            'oldest' => $query->oldest('id'),
            'name' => $query->orderBy('name'),
            'price_asc' => $query->orderBy('min_price'),
            'price_desc' => $query->orderByDesc('max_price'),
            'best_selling' => $query->orderByDesc('sold_count'),
            default => $query->latest('id'),
        };

        return ProductListResource::collection($query->paginate($this->perPage($request)));
    }

    /**
     * One product, with everything the edit form needs. Requires
     * `products.view`.
     */
    public function show(Product $product): ProductResource
    {
        return new ProductResource($product->load(self::DETAIL));
    }

    /**
     * Create a product. Requires `products.create`.
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $product = $this->writer->create($data);

        return ProductResource::make($product->load(self::DETAIL))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Edit a product. Requires `products.update`.
     *
     * Send only what changes. Sending `variants` replaces them all: include
     * the `id` of each variant to keep, and leave out any to delete.
     */
    public function update(UpdateProductRequest $request, Product $product): ProductResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        return new ProductResource($this->writer->update($product, $data)->load(self::DETAIL));
    }

    /**
     * Put a product on sale, take it off (`hidden`), or back to `draft`.
     * Requires `products.update`.
     */
    public function updateStatus(UpdateProductStatusRequest $request, Product $product): ProductResource
    {
        return new ProductResource(
            $this->writer->update($product, ['status' => $request->string('status')->toString()])->load(self::DETAIL),
        );
    }

    /**
     * Copy a product into a new draft - same details, variants and images,
     * new slug and SKUs. Requires `products.create`.
     */
    public function duplicate(Product $product): JsonResponse
    {
        $copy = $this->writer->duplicate($product);

        return ProductResource::make($copy->load(self::DETAIL))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Set the hand-picked related products, cross-sells and upsells.
     * Requires `products.update`.
     */
    public function updateLinks(SyncProductLinksRequest $request, Product $product): ProductResource
    {
        foreach (ProductLinkType::cases() as $type) {
            if ($request->has($type->value)) {
                /** @var list<int> $ids */
                $ids = array_map('intval', (array) $request->input($type->value));
                $this->writer->syncLinks($product, $type, $ids);
            }
        }

        return new ProductResource($product->refresh()->load(self::DETAIL));
    }

    /**
     * Delete a product. Requires `products.delete`. It disappears from the
     * shop and the back office; past orders keep their copy of it.
     */
    public function destroy(Product $product): JsonResponse
    {
        $this->writer->delete($product);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
