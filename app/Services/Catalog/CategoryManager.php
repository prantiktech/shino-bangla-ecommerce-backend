<?php

namespace App\Services\Catalog;

use App\Enums\ActivityLogName;
use App\Exceptions\CategoryCycleException;
use App\Exceptions\CategoryNotEmptyException;
use App\Models\Category;
use App\Services\Audit\AuditLogger;
use App\Services\Media\MediaAttacher;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Creates, edits, moves and deletes categories while keeping the nested set
 * intact.
 */
class CategoryManager
{
    protected const array ATTRIBUTES = [
        'name', 'description', 'vat_rate_bp', 'is_active', 'seo_title', 'seo_description', 'seo_keywords',
    ];

    public function __construct(
        protected SlugGenerator $slugs,
        protected MediaAttacher $media,
        protected AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Category
    {
        return DB::transaction(function () use ($data): Category {
            $category = new Category(Arr::only($data, self::ATTRIBUTES));
            $category->slug = $this->slugs->unique(Category::class, (string) ($data['slug'] ?? $data['name']));

            $parent = isset($data['parent_id']) ? Category::query()->findOrFail((int) $data['parent_id']) : null;
            $parent === null ? $category->saveAsRoot() : $category->appendToNode($parent)->save();

            $this->syncImages($category, $data);

            return $category->refresh();
        });
    }

    /**
     * Edit the details. Where a category sits in the tree changes only through
     * {@see move()}.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Category $category, array $data): Category
    {
        return DB::transaction(function () use ($category, $data): Category {
            $category->fill(Arr::only($data, self::ATTRIBUTES));

            if (isset($data['slug']) && is_string($data['slug']) && $data['slug'] !== '') {
                $category->slug = $this->slugs->unique(Category::class, $data['slug'], $category->id);
            }

            $category->save();
            $this->syncImages($category, $data);

            return $category->refresh();
        });
    }

    /**
     * Move a category, with everything beneath it, under a new parent (or to
     * the top level when `$parentId` is null) at a position among its new
     * siblings: 0 is first, null or anything past the end is last.
     *
     * @throws CategoryCycleException
     */
    public function move(Category $category, ?int $parentId, ?int $position): Category
    {
        return DB::transaction(function () use ($category, $parentId, $position): Category {
            $parent = $parentId === null ? null : Category::query()->findOrFail($parentId);
            $parentBefore = $category->parent_id;
            $positionBefore = $this->positionOf($category);

            if ($parent !== null && ($parent->is($category) || $parent->isDescendantOf($category))) {
                throw new CategoryCycleException;
            }

            // Siblings in display order, which for a nested set is `_lft`.
            //
            // Their `parent` is loaded because inserting next to one reads it
            // when the moved category is changing parent - and lazy loading is
            // refused outside production, so leaving it unloaded turns an
            // ordinary move into a 500 everywhere but the live server.
            $siblings = Category::query()
                ->where('parent_id', $parent?->id)
                ->whereKeyNot($category->id)
                ->with('parent')
                ->orderBy('_lft')
                ->get();

            $before = $position === null ? null : $siblings->get($position);
            $last = $siblings->last();

            match (true) {
                $before !== null => $category->insertBeforeNode($before),
                $last !== null => $category->insertAfterNode($last),
                $parent !== null => $category->appendToNode($parent)->save(),
                default => $category->saveAsRoot(),
            };

            $category->refresh();

            // A change of parent is in the category's own log entry; a new
            // place among the same siblings only touches the tree columns,
            // which that entry leaves out, so it is logged here.
            $positionAfter = $this->positionOf($category);

            if ($category->parent_id === $parentBefore && $positionAfter !== $positionBefore) {
                $this->audit->record(
                    ActivityLogName::Admin,
                    'category_moved',
                    "Moved {$category->name} from position ".($positionBefore + 1).' to '.($positionAfter + 1),
                    subject: $category,
                    changes: ['old' => ['position' => $positionBefore], 'attributes' => ['position' => $positionAfter]],
                );
            }

            return $category;
        });
    }

    /**
     * Where a category sits among its siblings, 0 being first.
     */
    protected function positionOf(Category $category): int
    {
        return Category::query()
            ->where('parent_id', $category->parent_id)
            ->where('_lft', '<', $category->getLft())
            ->count();
    }

    /**
     * Mark a category deleted. Only an empty one: its subcategories and
     * products would otherwise be left with nowhere to live.
     *
     * Products only "also shown" here do not count: they keep their main
     * category, and just stop being listed here.
     *
     * @throws CategoryNotEmptyException
     */
    public function delete(Category $category): void
    {
        if ($category->children()->exists() || $category->products()->exists()) {
            throw new CategoryNotEmptyException;
        }

        DB::transaction(static function () use ($category): void {
            $category->linkedProducts()->detach();
            $category->delete();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function syncImages(Category $category, array $data): void
    {
        foreach (['icon' => 'icon_image_id', 'banner' => 'banner_image_id'] as $collection => $field) {
            if (array_key_exists($field, $data)) {
                $this->media->sync($category, $collection, is_numeric($data[$field]) ? [(int) $data[$field]] : [], $field);
            }
        }
    }
}
