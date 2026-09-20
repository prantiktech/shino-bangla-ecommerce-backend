<?php

namespace App\Models;

use App\Enums\HomeSectionType;
use App\Models\Concerns\LogsAdminChanges;
use App\Observers\StorefrontCacheObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One row of the home page, as the owner arranged it.
 *
 * `settings` holds what differs between types - `limit`, `category_id`,
 * `mode` - rather than a column per type that most rows would leave empty.
 *
 * @property int $id
 * @property HomeSectionType $type
 * @property string|null $title
 * @property string|null $subtitle
 * @property bool $is_active
 * @property int $position
 * @property array<string, mixed>|null $settings
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 */
#[Fillable(['type', 'title', 'subtitle', 'is_active', 'position', 'settings', 'starts_at', 'ends_at'])]
#[ObservedBy(StorefrontCacheObserver::class)]
class HomeSection extends Model
{
    use LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'position' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => HomeSectionType::class,
            'is_active' => 'boolean',
            'position' => 'integer',
            'settings' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * Sections that belong on the page right now.
     *
     * @param  Builder<HomeSection>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->where('is_active', true)
            ->where(static fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(static fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderBy('position')
            ->orderBy('id');
    }

    /**
     * @return HasMany<HomeSectionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(HomeSectionItem::class)->orderBy('position')->orderBy('id');
    }

    /**
     * A setting with a sensible fallback, since `settings` may be null or
     * missing the key entirely.
     */
    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    /**
     * How many things this section shows, within reason: a section asking for
     * five hundred products would undo the point of a cached home page.
     */
    public function limit(int $default = 12): int
    {
        $limit = $this->setting('limit', $default);

        return is_numeric($limit) ? max(1, min(48, (int) $limit)) : $default;
    }

    public function heading(): string
    {
        return $this->title ?? $this->type->defaultTitle();
    }

    /**
     * The next moment this section starts or stops mattering, so the cached
     * home page can be told to expire then rather than showing a sale that
     * ended an hour ago.
     */
    public function nextBoundary(): ?\Illuminate\Support\Carbon
    {
        $boundaries = array_filter(
            [$this->starts_at, $this->ends_at],
            static fn (?\Illuminate\Support\Carbon $at): bool => $at !== null && $at->isFuture(),
        );

        return $boundaries === [] ? null : min($boundaries);
    }
}
