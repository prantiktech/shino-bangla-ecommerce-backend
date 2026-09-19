<?php

namespace App\Models;

use App\Models\Concerns\LogsAdminChanges;
use Database\Factories\OptionTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A kind of choice a product can offer: Size, Weight, Volume.
 *
 * @property int $id
 * @property string $name
 */
#[Fillable(['name'])]
class OptionType extends Model
{
    /** @use HasFactory<OptionTypeFactory> */
    use HasFactory, LogsAdminChanges, SoftDeletes;

    /**
     * @return HasMany<ProductOption, $this>
     */
    public function productOptions(): HasMany
    {
        return $this->hasMany(ProductOption::class);
    }
}
