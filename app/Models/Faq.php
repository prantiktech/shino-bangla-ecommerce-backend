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
 * A question customers keep asking, and the shop's answer. `group` lets the
 * frontend show them under headings - Delivery, Payment, Returns.
 *
 * @property int $id
 * @property string $question
 * @property string $answer
 * @property string|null $group
 * @property bool $is_active
 * @property int $position
 */
#[Fillable(['question', 'answer', 'group', 'is_active', 'position'])]
#[ObservedBy(ContentCacheObserver::class)]
class Faq extends Model
{
    use LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['is_active' => true, 'position' => 0];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'position' => 'integer'];
    }

    /**
     * @param  Builder<Faq>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('is_active', true)->orderBy('position')->orderBy('id');
    }
}
