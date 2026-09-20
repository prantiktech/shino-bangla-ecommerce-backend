<?php

namespace App\Models;

use App\Observers\StorefrontCacheObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One thing an administrator put in a home page section, and where in it.
 *
 * @property int $id
 * @property int $home_section_id
 * @property string $item_type
 * @property int $item_id
 * @property int $position
 */
#[Fillable(['item_type', 'item_id', 'position'])]
#[ObservedBy(StorefrontCacheObserver::class)]
class HomeSectionItem extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /**
     * @return BelongsTo<HomeSection, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(HomeSection::class, 'home_section_id');
    }

    /**
     * The product, category, brand or banner this row points at.
     *
     * @return MorphTo<Model, $this>
     */
    public function item(): MorphTo
    {
        return $this->morphTo();
    }
}
