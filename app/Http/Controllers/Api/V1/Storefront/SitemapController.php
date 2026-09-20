<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Enums\CacheNamespace;
use App\Enums\ProductStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Services\Cache\CacheVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Everything the frontend needs to build its sitemap.xml: the slug and last
 * change of every page worth indexing.
 *
 * The API does not render XML - nothing here renders markup - so this returns
 * the list and the frontend writes the file. `type` picks one kind at a time,
 * because ten thousand products do not belong in one response with everything
 * else; `page` walks through them.
 */
class SitemapController extends Controller
{
    protected const int PER_PAGE = 1000;

    public function __invoke(Request $request, CacheVersion $versions): CatalogArrayResource
    {
        $type = $request->string('type', 'products')->toString();
        $page = max(1, $request->integer('page', 1));

        $key = $versions->key("sitemap:{$type}:{$page}", CacheNamespace::Catalog, CacheNamespace::Content);

        /** @var array<string, mixed> $entries */
        $entries = Cache::remember($key, now()->addHour(), fn (): array => $this->entries($type, $page));

        return new CatalogArrayResource($entries);
    }

    /**
     * @return array<string, mixed>
     */
    protected function entries(string $type, int $page): array
    {
        $offset = ($page - 1) * self::PER_PAGE;

        $rows = match ($type) {
            'categories' => Category::query()->where('is_active', true)->orderBy('id'),
            'brands' => Brand::query()->where('is_active', true)->orderBy('id'),
            'pages' => Page::query()->published()->orderBy('id'),
            default => Product::query()->where('status', ProductStatus::Active)->orderBy('id'),
        };

        $total = (clone $rows)->toBase()->count();

        $items = $rows->offset($offset)
            ->limit(self::PER_PAGE)
            ->get(['id', 'slug', 'updated_at'])
            ->map(static fn ($row): array => [
                'slug' => $row->slug,
                'updated_at' => $row->updated_at?->toAtomString(),
            ])
            ->all();

        return [
            'type' => $type,
            'page' => $page,
            'per_page' => self::PER_PAGE,
            'total' => $total,
            'has_more' => $offset + count($items) < $total,
            'items' => array_values($items),
        ];
    }
}
