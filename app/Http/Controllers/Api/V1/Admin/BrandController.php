<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\BrandInUseException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreBrandRequest;
use App\Http\Requests\Api\V1\Admin\UpdateBrandRequest;
use App\Http\Resources\Api\V1\Admin\BrandResource;
use App\Models\Brand;
use App\Services\Catalog\SlugGenerator;
use App\Services\Media\MediaAttacher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brands, as the back office manages them.
 */
class BrandController extends Controller
{
    protected const array ATTRIBUTES = [
        'name', 'description', 'is_active', 'sort_order', 'seo_title', 'seo_description', 'seo_keywords',
    ];

    public function __construct(
        protected SlugGenerator $slugs,
        protected MediaAttacher $media,
    ) {}

    /**
     * List brands, in display order. Requires `brands.view`.
     *
     * `q` searches by name.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $brands = Brand::query()
            ->when($request->filled('q'), fn ($query) => $query->where('name', 'like', '%'.$request->string('q')->toString().'%'))
            ->with('logo')
            ->withCount('products')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->paginate($this->perPage($request));

        return BrandResource::collection($brands);
    }

    /**
     * One brand. Requires `brands.view`.
     */
    public function show(Brand $brand): BrandResource
    {
        return new BrandResource($brand->load(['logo', 'banner'])->loadCount('products'));
    }

    /**
     * Create a brand. Requires `brands.create`.
     */
    public function store(StoreBrandRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $brand = DB::transaction(function () use ($data): Brand {
            $brand = new Brand(Arr::only($data, self::ATTRIBUTES));
            $brand->slug = $this->slugs->unique(Brand::class, (string) ($data['slug'] ?? $data['name']));
            $brand->save();

            $this->syncImages($brand, $data);

            return $brand;
        });

        return BrandResource::make($brand->load(['logo', 'banner']))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Edit a brand. Requires `brands.update`.
     */
    public function update(UpdateBrandRequest $request, Brand $brand): BrandResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        DB::transaction(function () use ($brand, $data): void {
            $brand->fill(Arr::only($data, self::ATTRIBUTES));

            if (isset($data['slug']) && is_string($data['slug']) && $data['slug'] !== '') {
                $brand->slug = $this->slugs->unique(Brand::class, $data['slug'], $brand->id);
            }

            $brand->save();
            $this->syncImages($brand, $data);
        });

        return new BrandResource($brand->refresh()->load(['logo', 'banner']));
    }

    /**
     * Delete a brand. Requires `brands.delete`. A brand products still carry
     * cannot be deleted (`409 BRAND_IN_USE`).
     */
    public function destroy(Brand $brand): JsonResponse
    {
        if ($brand->products()->exists()) {
            throw new BrandInUseException;
        }

        $brand->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function syncImages(Brand $brand, array $data): void
    {
        foreach (['logo' => 'logo_image_id', 'banner' => 'banner_image_id'] as $collection => $field) {
            if (array_key_exists($field, $data)) {
                $this->media->sync($brand, $collection, array_filter([$data[$field]]), $field);
            }
        }
    }
}
