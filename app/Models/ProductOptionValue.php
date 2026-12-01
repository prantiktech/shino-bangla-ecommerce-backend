<?php

namespace App\Models;

use App\Models\Concerns\HasMedia;
use App\Services\Catalog\SearchTextBuilder;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * One value of a product's option: "5" + "kg", "M", "500" + "ml", "Red".
 *
 * A value of the product's first option can carry a picture (`image`): picking
 * Red shows Red's picture for every Red variant that has none of its own.
 *
 * @property int $id
 * @property int $product_option_id
 * @property int $option_type_id
 * @property string $value
 * @property string|null $unit
 * @property string $normalized
 * @property int $position
 */
#[Fillable(['product_option_id', 'option_type_id', 'value', 'unit', 'normalized', 'position'])]
class ProductOptionValue extends Model
{
    use HasMedia;

    /**
     * The value as a shopper reads it: "5 kg", "M".
     */
    public function label(): string
    {
        return trim($this->value.' '.($this->unit ?? ''));
    }

    /**
     * The form filters match on, so "5 KG", "5kg", "5 kg" and "৫ kg" are one
     * choice.
     */
    public static function normalize(string $value, ?string $unit): string
    {
        return (string) preg_replace('/\s+/u', '', SearchTextBuilder::normalize($value.($unit ?? '')));
    }

    /**
     * @return BelongsTo<ProductOption, $this>
     */
    public function productOption(): BelongsTo
    {
        return $this->belongsTo(ProductOption::class);
    }

    /**
     * @return MorphOne<Media, $this>
     */
    public function image(): MorphOne
    {
        return $this->mediaOne('image');
    }
}
