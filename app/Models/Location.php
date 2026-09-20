<?php

namespace App\Models;

use App\Enums\LocationLevel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A division or district of Bangladesh.
 *
 * @property int $id
 * @property int|null $parent_id
 * @property LocationLevel $level
 * @property string $name
 * @property string|null $name_bn
 */
#[Fillable(['parent_id', 'level', 'name', 'name_bn'])]
class Location extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['level' => LocationLevel::class];
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Location, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }
}
