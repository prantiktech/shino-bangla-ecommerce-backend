<?php

namespace App\Models;

use App\Enums\ProductLinkType;
use App\Enums\ProductStatus;
use App\Models\Concerns\HasMedia;
use App\Models\Concerns\LogsAdminChanges;
use App\Observers\CatalogCacheObserver;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * What a shopper browses. What they buy is one of its variants.
 *
 * Write products through {@see \App\Services\Catalog\ProductWriter}, which
 * keeps the variants, option values and summary columns consistent; saving
 * the model directly can leave a product with no variant or a stale price
 * range.
 *
 * Money is in poisha.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property int|null $brand_id
 * @property int $category_id
 * @property string|null $short_description
 * @property string|null $description
 * @property list<array{key: string, value: string}>|null $specifications
 * @property string|null $video_url
 * @property ProductStatus $status
 * @property bool $is_featured
 * @property bool $is_trending
 * @property bool $is_new_arrival
 * @property bool $is_best_seller
 * @property bool $shipping_charge_per_piece
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property string|null $seo_keywords
 * @property int $min_price
 * @property int $max_price
 * @property bool $in_stock
 * @property string $rating_avg
 * @property int $rating_count
 * @property int $sold_count
 * @property int $view_count
 * @property string|null $search_text
 * @property \Illuminate\Support\Carbon|null $published_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
#[Fillable([
    'name', 'slug', 'brand_id', 'category_id', 'short_description', 'description', 'specifications',
    'video_url', 'status', 'is_featured', 'is_trending', 'is_new_arrival', 'is_best_seller',
    'shipping_charge_per_piece',
    'seo_title', 'seo_description', 'seo_keywords',
])]
#[ObservedBy(CatalogCacheObserver::class)]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, HasMedia, LogsAdminChanges, SoftDeletes;

    /**
     * Mirrors the column defaults, so a product created in this request reads
     * the same as one loaded from the database - and saving it again is not
     * logged as a change from null to false.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'is_featured' => false,
        'is_trending' => false,
        'is_new_arrival' => false,
        'is_best_seller' => false,
        'shipping_charge_per_piece' => true,
        'min_price' => 0,
        'max_price' => 0,
        'in_stock' => false,
        'rating_avg' => 0,
        'rating_count' => 0,
        'sold_count' => 0,
        'view_count' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'specifications' => 'array',
            'status' => ProductStatus::class,
            'is_featured' => 'boolean',
            'is_trending' => 'boolean',
            'is_new_arrival' => 'boolean',
            'is_best_seller' => 'boolean',
            'shipping_charge_per_piece' => 'boolean',
            'min_price' => 'integer',
            'max_price' => 'integer',
            'in_stock' => 'boolean',
            'rating_count' => 'integer',
            'sold_count' => 'integer',
            'view_count' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    /**
     * @return list<string>
     */
    protected function derivedAttributes(): array
    {
        return ['min_price', 'max_price', 'in_stock', 'rating_avg', 'rating_count', 'sold_count', 'view_count', 'search_text'];
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Products listed under any of these categories: filed there as their
     * main category, or added there with "Also show in". Each product comes
     * back once, however many of the categories it is in.
     *
     * @param  Builder<Product>  $query
     * @param  list<int>|\Illuminate\Contracts\Database\Query\Builder|Builder<Category>  $categoryIds  ids, or a query selecting them
     */
    public function scopeListedIn(Builder $query, mixed $categoryIds): void
    {
        $query->where(static fn (Builder $query) => $query
            ->whereIn('products.category_id', $categoryIds)
            ->orWhereExists(static fn ($exists) => $exists
                ->selectRaw('1')
                ->from('category_product')
                ->whereColumn('category_product.product_id', 'products.id')
                ->whereIn('category_product.category_id', $categoryIds)));
    }

    /**
     * The other categories the product is also listed under, besides its
     * main `category`. They only affect where it is listed: VAT, the
     * breadcrumb and reports follow the main category. Deleted categories
     * drop out on their own (Category is soft-deleting).
     *
     * @return BelongsToMany<Category, $this>
     */
    public function additionalCategories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'category_product')
            ->withPivot('position')
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /**
     * The product's own delivery charge in each zone that has one. In a zone
     * without a row the product pays the zone's normal rate.
     *
     * @return HasMany<ProductShippingCharge, $this>
     */
    public function shippingCharges(): HasMany
    {
        return $this->hasMany(ProductShippingCharge::class)->whereHas('zone')->orderBy('shipping_zone_id');
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The variant shown first, and the only one for a product sold in one form.
     *
     * @return HasOne<ProductVariant, $this>
     */
    public function defaultVariant(): HasOne
    {
        return $this->hasOne(ProductVariant::class)->where('is_default', true);
    }

    /**
     * @return HasOne<ProductOption, $this>
     */
    public function option(): HasOne
    {
        // The first option: what single-option screens and older clients show.
        return $this->hasOne(ProductOption::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Every option the product offers (up to three: Color, Size...), in order.
     *
     * @return HasMany<ProductOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(ProductOption::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }

    /**
     * Every hand-picked link from this product, of all types.
     *
     * @return BelongsToMany<Product, $this>
     */
    public function links(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'product_links', 'product_id', 'linked_product_id')
            ->withPivot(['type', 'position'])
            ->orderByPivot('position');
    }

    /**
     * @return BelongsToMany<Product, $this>
     */
    public function linksOfType(ProductLinkType $type): BelongsToMany
    {
        return $this->links()->wherePivot('type', $type->value);
    }

    /**
     * @return MorphOne<Media, $this>
     */
    public function mainImage(): MorphOne
    {
        return $this->mediaOne('main');
    }

    /**
     * @return MorphMany<Media, $this>
     */
    public function gallery(): MorphMany
    {
        return $this->mediaMany('gallery');
    }
}
