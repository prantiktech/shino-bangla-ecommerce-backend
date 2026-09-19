<?php

namespace App\Models;

use App\Models\Concerns\HasMedia;
use App\Models\Concerns\LogsAdminChanges;
use App\Observers\CatalogCacheObserver;
use Database\Factories\BrandFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property bool $is_active
 * @property int $sort_order
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property string|null $seo_keywords
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
#[Fillable(['name', 'slug', 'description', 'is_active', 'sort_order', 'seo_title', 'seo_description', 'seo_keywords'])]
#[ObservedBy(CatalogCacheObserver::class)]
class Brand extends Model
{
    /** @use HasFactory<BrandFactory> */
    use HasFactory, HasMedia, LogsAdminChanges, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * @return MorphOne<Media, $this>
     */
    public function logo(): MorphOne
    {
        return $this->mediaOne('logo');
    }

    /**
     * @return MorphOne<Media, $this>
     */
    public function banner(): MorphOne
    {
        return $this->mediaOne('banner');
    }
}
