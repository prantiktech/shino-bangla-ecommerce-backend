<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A pricing tier for shoppers.
 *
 * Only "Retail", the default, exists; nothing in the API creates or edits
 * groups yet. Prices are resolved per group so that approved business accounts
 * can later be given their own without reworking pricing.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property bool $is_default
 */
#[Fillable(['name', 'slug', 'is_default'])]
class CustomerGroup extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
