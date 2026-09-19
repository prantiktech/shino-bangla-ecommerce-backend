<?php

namespace App\Http\Controllers\Api\V1\Catalog;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Services\Catalog\CatalogIndex;
use App\Services\Tax\TaxService;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shop's categories. Only active categories under active parents appear.
 */
class CategoryController extends Controller
{
    public function __construct(protected CatalogIndex $index) {}

    /**
     * The whole category tree, nested, for menus - each with its icon and how
     * many products it holds including its subcategories.
     */
    public function index(): CatalogArrayResource
    {
        return new CatalogArrayResource($this->index->tree());
    }

    /**
     * A category page: its details, SEO fields, breadcrumb trail and
     * subcategories. List its products with `GET /products?category={slug}`.
     */
    public function show(string $slug, TaxService $tax): CatalogArrayResource
    {
        $category = $this->index->categoryBySlug($slug) ?? throw new NotFoundHttpException;
        $categories = $this->index->categories();
        $id = (int) $category['id'];

        return new CatalogArrayResource([
            'id' => $id,
            'name' => $category['name'],
            'slug' => $category['slug'],
            'description' => $category['description'],
            'icon' => $category['icon'],
            'banner' => $category['banner'],
            'product_count' => $category['product_count'],
            'vat_rate_bp' => $tax->rateForCategory($id),
            'breadcrumbs' => $this->index->breadcrumbs($id),
            'children' => array_map(static fn (int $childId): array => [
                'id' => $childId,
                'name' => $categories[$childId]['name'],
                'slug' => $categories[$childId]['slug'],
                'icon' => $categories[$childId]['icon'],
                'product_count' => $categories[$childId]['product_count'],
            ], $categories[$id]['children']),
            'seo' => [
                'title' => $category['seo_title'] ?? $category['name'],
                'description' => $category['seo_description'] ?? $category['description'],
                'keywords' => $category['seo_keywords'],
            ],
        ]);
    }
}
