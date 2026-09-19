<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The option a product offers (its Size, say), and the values it comes in.
 *
 * @property int $id
 * @property int $product_id
 * @property int $option_type_id
 * @property int $position
 */
#[Fillable(['product_id', 'option_type_id', 'position'])]
class ProductOption extends Model
{
    /**
     * @return BelongsTo<OptionType, $this>
     */
    public function optionType(): BelongsTo
    {
        return $this->belongsTo(OptionType::class)->withTrashed();
    }

    /**
     * @return HasMany<ProductOptionValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(ProductOptionValue::class)->orderBy('position');
    }
}
