<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StorePageRequest;
use App\Http\Requests\Api\V1\Admin\UpdatePageRequest;
use App\Http\Resources\Api\V1\Admin\PageResource;
use App\Models\Page;
use App\Services\Catalog\SlugGenerator;
use App\Services\Content\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The shop's standing pages - about us, delivery, returns, privacy.
 *
 * `content` is HTML, and is sanitised on the way in: the frontend renders it
 * as markup, so a script tag stored here would run in a customer's browser.
 */
class PageController extends Controller
{
    public function __construct(
        protected HtmlSanitizer $sanitizer,
        protected SlugGenerator $slugs,
    ) {}

    public function index(): AnonymousResourceCollection
    {
        return PageResource::collection(Page::query()->orderBy('title')->get());
    }

    public function show(Page $page): PageResource
    {
        return new PageResource($page);
    }

    public function store(StorePageRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $page = Page::query()->create($this->attributes($data));

        return PageResource::make($page)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdatePageRequest $request, Page $page): PageResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $page->update($this->attributes($data, $page));

        return new PageResource($page->refresh());
    }

    public function destroy(Page $page): JsonResponse
    {
        $page->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function attributes(array $data, ?Page $page = null): array
    {
        $attributes = array_intersect_key($data, array_flip([
            'slug', 'title', 'is_active', 'seo_title', 'seo_description',
        ]));

        if (array_key_exists('content', $data)) {
            $attributes['content'] = $this->sanitizer->clean(is_string($data['content']) ? $data['content'] : null);
        }

        if (! array_key_exists('slug', $attributes) && $page === null) {
            $attributes['slug'] = $this->slugs->unique(Page::class, (string) ($data['title'] ?? ''));
        }

        return $attributes;
    }
}
