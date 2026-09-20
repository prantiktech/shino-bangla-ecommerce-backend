<?php

namespace App\Models;

use App\Models\Concerns\LogsAdminChanges;
use App\Observers\ContentCacheObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A standing page of the shop - about us, delivery, returns, privacy.
 *
 * `content` is HTML written in the back office and sanitised on the way in,
 * because the frontend renders it as markup.
 *
 * @property int $id
 * @property string $slug
 * @property string $title
 * @property string|null $content
 * @property bool $is_active
 * @property string|null $seo_title
 * @property string|null $seo_description
 */
#[Fillable(['slug', 'title', 'content', 'is_active', 'seo_title', 'seo_description'])]
#[ObservedBy(ContentCacheObserver::class)]
class Page extends Model
{
    use LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['is_active' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * @param  Builder<Page>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
