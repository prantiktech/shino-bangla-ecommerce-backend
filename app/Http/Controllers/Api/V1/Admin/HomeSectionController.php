<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Enums\HomeSectionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ReorderHomeSectionsRequest;
use App\Http\Requests\Api\V1\Admin\StoreHomeSectionRequest;
use App\Http\Requests\Api\V1\Admin\UpdateHomeSectionRequest;
use App\Http\Resources\Api\V1\Admin\HomeSectionResource;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Models\HomeSection;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The home page, as the owner arranges it. Requires `storefront.view` to read
 * and `storefront.update` to change.
 *
 * Each section is a row on the page. Some work themselves out - best sellers,
 * new arrivals, the running flash sale - and some are picked by hand, which is
 * what `item_ids` is for: the products, categories or brands to show, in the
 * order given.
 *
 * `GET /admin/home-sections/types` lists the kinds of section that can be
 * added and what each one needs, so the editor does not hard-code them.
 */
class HomeSectionController extends Controller
{
    /**
     * Every section, in the order they appear.
     */
    public function index(): AnonymousResourceCollection
    {
        $sections = HomeSection::query()
            ->with('items')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return HomeSectionResource::collection($sections);
    }

    /**
     * The kinds of section that can be added.
     */
    public function types(): CatalogArrayResource
    {
        return new CatalogArrayResource(array_map(static fn (HomeSectionType $type): array => [
            'type' => $type->value,
            'default_title' => $type->defaultTitle(),
            'picks_items' => $type->isPicked(),
            'needs_category' => $type->needsCategory(),
            'shows_products' => $type->showsProducts(),
        ], HomeSectionType::cases()));
    }

    public function show(HomeSection $homeSection): HomeSectionResource
    {
        return new HomeSectionResource($homeSection->load('items'));
    }

    public function store(StoreHomeSectionRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $section = DB::transaction(function () use ($data): HomeSection {
            $section = HomeSection::query()->create($this->attributes($data));
            $this->syncItems($section, $data);

            return $section;
        });

        return HomeSectionResource::make($section->load('items'))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Change a section. Sending `item_ids` replaces what it holds.
     */
    public function update(UpdateHomeSectionRequest $request, HomeSection $homeSection): HomeSectionResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        DB::transaction(function () use ($homeSection, $data): void {
            $homeSection->update($this->attributes($data));
            $this->syncItems($homeSection, $data);
        });

        return new HomeSectionResource($homeSection->refresh()->load('items'));
    }

    /**
     * Put the sections in a new order, by sending their ids in the order they
     * should appear.
     */
    public function reorder(ReorderHomeSectionsRequest $request, AuditLogger $audit): AnonymousResourceCollection
    {
        /** @var list<int> $ids */
        $ids = array_map('intval', (array) $request->input('ids'));
        $before = $this->order();

        DB::transaction(static function () use ($ids): void {
            foreach ($ids as $position => $id) {
                HomeSection::query()->whereKey($id)->update(['position' => $position]);
            }
        });

        $after = $this->order();

        // Written by query, so the model's own logging never sees it.
        if ($after !== $before) {
            $audit->record(
                ActivityLogName::Admin,
                'home_sections_reordered',
                'Reordered the home page sections',
                changes: ['old' => ['order' => $before], 'attributes' => ['order' => $after]],
                causer: $this->authenticatedUser($request),
            );
        }

        return $this->index();
    }

    /**
     * The sections as they stand, top to bottom, by title - what someone
     * reading the log would recognise.
     *
     * @return list<string>
     */
    protected function order(): array
    {
        return array_values(HomeSection::query()
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'title', 'type'])
            ->map(static fn (HomeSection $section): string => "#{$section->id} ".($section->title ?? $section->type->value))
            ->all());
    }

    public function destroy(HomeSection $homeSection): JsonResponse
    {
        $homeSection->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function attributes(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'type', 'title', 'subtitle', 'is_active', 'position', 'settings', 'starts_at', 'ends_at',
        ]));
    }

    /**
     * Replace what a hand-picked section holds.
     *
     * The order they are sent in is the order they appear, which is the whole
     * point of picking them by hand.
     *
     * @param  array<string, mixed>  $data
     */
    protected function syncItems(HomeSection $section, array $data): void
    {
        if (! array_key_exists('item_ids', $data)) {
            return;
        }

        $class = $section->type->itemClass();

        $section->items()->delete();

        if ($class === null) {
            return;
        }

        $morphType = (new $class)->getMorphClass();

        foreach (array_values(array_unique(array_map('intval', (array) $data['item_ids']))) as $position => $id) {
            $section->items()->create([
                'item_type' => $morphType,
                'item_id' => $id,
                'position' => $position,
            ]);
        }
    }
}
