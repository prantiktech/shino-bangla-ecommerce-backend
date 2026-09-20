<?php

namespace App\Models;

use App\Enums\BannerType;
use App\Models\Concerns\HasMedia;
use App\Models\Concerns\LogsAdminChanges;
use App\Observers\StorefrontCacheObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A picture on the home page: a slide in the top panel, or an offer strip.
 *
 * Banners can be scheduled, so a sale banner put up on Thursday appears on
 * Thursday without anybody being awake for it.
 *
 * @property int $id
 * @property BannerType $type
 * @property string|null $title
 * @property string|null $subtitle
 * @property string|null $button_label
 * @property string|null $link_url
 * @property bool $is_active
 * @property int $position
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 */
#[Fillable(['type', 'title', 'subtitle', 'button_label', 'link_url', 'is_active', 'position', 'starts_at', 'ends_at'])]
#[ObservedBy(StorefrontCacheObserver::class)]
class Banner extends Model
{
    use HasMedia, LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'type' => BannerType::Slider->value,
        'is_active' => true,
        'position' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => BannerType::class,
            'is_active' => 'boolean',
            'position' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * Banners that should be on the shop right now.
     *
     * @param  Builder<Banner>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->where('is_active', true)
            ->where(static fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(static fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }

    /**
     * @return MorphOne<Media, $this>
     */
    public function image(): MorphOne
    {
        return $this->mediaOne('banner');
    }

    /**
     * The smaller picture to use on a phone, where one was uploaded.
     *
     * @return MorphOne<Media, $this>
     */
    public function mobileImage(): MorphOne
    {
        return $this->mediaOne('banner_mobile');
    }
}
