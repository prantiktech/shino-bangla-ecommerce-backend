<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Services\Catalog\CatalogIndex;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shop's brands. Only active brands appear.
 */
class BrandController extends Controller
{
    public function __construct(protected CatalogIndex $index) {}

    /**
     * Every active brand in display order, with its logo and product count.
     */
    public function index(): CatalogArrayResource
    {
        return new CatalogArrayResource(array_values(array_map(static fn (array $brand): array => [
            'id' => $brand['id'],
            'name' => $brand['name'],
            'slug' => $brand['slug'],
            'logo' => $brand['logo'],
            'product_count' => $brand['product_count'],
        ], $this->index->brands())));
    }

    /**
     * A brand page. List its products with `GET /products?brand={slug}`.
     */
    public function show(string $slug): CatalogArrayResource
    {
        $brand = collect($this->index->brands())->firstWhere('slug', $slug) ?? throw new NotFoundHttpException;

        return new CatalogArrayResource([
            'id' => $brand['id'],
            'name' => $brand['name'],
            'slug' => $brand['slug'],
            'description' => $brand['description'],
            'logo' => $brand['logo'],
            'banner' => $brand['banner'],
            'product_count' => $brand['product_count'],
            'seo' => [
                'title' => $brand['seo_title'] ?? $brand['name'],
                'description' => $brand['seo_description'] ?? $brand['description'],
                'keywords' => $brand['seo_keywords'],
            ],
        ]);
    }
}
