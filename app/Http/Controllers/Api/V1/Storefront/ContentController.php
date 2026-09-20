<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Enums\CacheNamespace;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Models\Faq;
use App\Models\Page;
use App\Services\Cache\CacheVersion;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shop's standing pages and its answers to common questions.
 *
 * Both change rarely and are read constantly, so both are cached until staff
 * edit them. Only arrays go into the cache, never models - the configured
 * store refuses to serialise objects.
 */
class ContentController extends Controller
{
    public function __construct(protected CacheVersion $versions) {}

    /**
     * One page by its slug - `about-us`, `delivery`, `returns`. `content` is
     * sanitised HTML, ready to render.
     */
    public function page(string $slug): CatalogArrayResource
    {
        /** @var array<string, mixed>|null $page */
        $page = Cache::remember(
            $this->versions->key("page:{$slug}", CacheNamespace::Content),
            now()->addDay(),
            static fn (): ?array => Page::query()
                ->published()
                ->where('slug', $slug)
                ->first()
                ?->only(['slug', 'title', 'content', 'seo_title', 'seo_description', 'updated_at']),
        );

        return new CatalogArrayResource($page ?? throw new NotFoundHttpException);
    }

    /**
     * Every published question, in the order staff put them, with its `group`
     * so the frontend can show them under headings.
     */
    public function faqs(): CatalogArrayResource
    {
        /** @var list<array<string, mixed>> $faqs */
        $faqs = Cache::remember(
            $this->versions->key('faqs', CacheNamespace::Content),
            now()->addDay(),
            static fn (): array => Faq::query()
                ->published()
                ->get(['id', 'question', 'answer', 'group'])
                ->map(static fn (Faq $faq): array => [
                    'id' => $faq->id,
                    'question' => $faq->question,
                    'answer' => $faq->answer,
                    'group' => $faq->group,
                ])
                ->all(),
        );

        return new CatalogArrayResource($faqs);
    }

    /**
     * The pages the frontend should list in its footer, without their bodies.
     */
    public function pages(): CatalogArrayResource
    {
        /** @var list<array<string, mixed>> $pages */
        $pages = Cache::remember(
            $this->versions->key('page-index', CacheNamespace::Content),
            now()->addDay(),
            static fn (): array => Page::query()
                ->published()
                ->orderBy('title')
                ->get(['id', 'slug', 'title'])
                ->map(static fn (Page $page): array => ['slug' => $page->slug, 'title' => $page->title])
                ->all(),
        );

        return new CatalogArrayResource($pages);
    }
}
