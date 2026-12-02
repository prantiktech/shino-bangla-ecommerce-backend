<?php

namespace App\Models;

use App\Models\Concerns\HasMedia;
use App\Models\Concerns\LogsAdminChanges;
use App\Observers\CatalogCacheObserver;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Kalnoy\Nestedset\NodeTrait;
use Kalnoy\Nestedset\QueryBuilder;
use LogicException;

/**
 * A category, nested to any depth.
 *
 * Kept as a nested set, so all descendants of a category, or all of its
 * ancestors, come back in one indexed query. Siblings are ordered by their
 * position in the tree; move a category with the nested set methods
 * (`appendToNode`, `insertBeforeNode`), never by writing `_lft`/`_rgt`.
 *
 * @property int $id
 * @property int|null $parent_id
 * @property int $_lft
 * @property int $_rgt
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property int|null $vat_rate_bp
 * @property bool $is_active
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property string|null $seo_keywords
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
#[Fillable(['name', 'slug', 'description', 'vat_rate_bp', 'is_active', 'seo_title', 'seo_description', 'seo_keywords'])]
#[ObservedBy(CatalogCacheObserver::class)]
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory, HasMedia, LogsAdminChanges, NodeTrait, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'vat_rate_bp' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * A query with the nested set methods (`descendantsOf`, `whereIsRoot`,
     * `withDepth`...) on it. `Category::query()` returns the same object at
     * runtime; this only makes the type say so.
     */
    public static function tree(): QueryBuilder
    {
        $query = static::query();

        if (! $query instanceof QueryBuilder) {
            throw new LogicException('Category queries must use the nested set query builder.');
        }

        return $query;
    }

    /**
     * Products filed directly in this category, not in its subcategories.
     *
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * The ids of a category and every category below it, hidden ones
     * included - for back office filters, which show everything.
     *
     * @return list<int>
     */
    public static function selfAndDescendantIds(int $categoryId): array
    {
        return array_values(array_map(
            'intval',
            self::tree()->whereDescendantOrSelf($categoryId)->toBase()->pluck('id')->all(),
        ));
    }

    /**
     * Products whose main category is elsewhere but which are also listed
     * here ("Also show in"). They do not stop the category being deleted.
     *
     * @return BelongsToMany<Product, $this>
     */
    public function linkedProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'category_product')->withTimestamps();
    }

    /**
     * @return MorphOne<Media, $this>
     */
    public function icon(): MorphOne
    {
        return $this->mediaOne('icon');
    }

    /**
     * @return MorphOne<Media, $this>
     */
    public function banner(): MorphOne
    {
        return $this->mediaOne('banner');
    }
}
