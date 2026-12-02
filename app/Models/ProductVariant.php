<?php

namespace App\Models;

use App\Models\Concerns\HasMedia;
use App\Models\Concerns\LogsAdminChanges;
use App\Observers\CatalogCacheObserver;
use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A purchasable form of a product - "5 kg", "M8 x 40mm" - with its own SKU,
 * price and stock. A product sold in one form has a single default variant.
 *
 * Money is in poisha. Read what a shopper pays through the pricing service,
 * not from these columns directly: prices will come to depend on who is
 * buying and how many.
 *
 * @property int $id
 * @property int $product_id
 * @property string $sku
 * @property bool $is_default
 * @property int $price
 * @property int|null $discount_price
 * @property int|null $cost_price
 * @property int $stock
 * @property int|null $low_stock_threshold
 * @property int $min_order_qty
 * @property int|null $max_order_qty
 * @property int|null $weight_grams
 * @property bool $is_active
 * @property int $position
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
#[Fillable([
    'sku', 'is_default', 'price', 'discount_price', 'cost_price', 'stock', 'low_stock_threshold',
    'min_order_qty', 'max_order_qty', 'weight_grams', 'is_active', 'position',
])]
#[ObservedBy(CatalogCacheObserver::class)]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasFactory, HasMedia, LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_default' => false,
        'stock' => 0,
        'min_order_qty' => 1,
        'is_active' => true,
        'position' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'price' => 'integer',
            'discount_price' => 'integer',
            'cost_price' => 'integer',
            'stock' => 'integer',
            'low_stock_threshold' => 'integer',
            'min_order_qty' => 'integer',
            'max_order_qty' => 'integer',
            'weight_grams' => 'integer',
            'is_active' => 'boolean',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * The option values that make this variant what it is: one per option the
     * product offers (none for a product sold in one form), in the order the
     * product lists its options - Color before Size.
     *
     * @return BelongsToMany<ProductOptionValue, $this>
     */
    public function optionValues(): BelongsToMany
    {
        return $this->belongsToMany(ProductOptionValue::class, 'variant_option_values')
            ->orderBy(
                ProductOption::query()
                    ->select('position')
                    ->whereColumn('product_options.id', 'product_option_values.product_option_id'),
            )
            ->orderBy('product_option_values.id');
    }

    /**
     * What the variant is, as a shopper reads it: "Red / 6 mm", "5 kg". Null
     * for a product sold in one form. Loads the values if they are not.
     */
    public function optionLabel(): ?string
    {
        $labels = $this->optionValues->map(static fn (ProductOptionValue $value): string => $value->label())->filter()->values();

        return $labels->isEmpty() ? null : $labels->implode(' / ');
    }

    /**
     * @return MorphOne<Media, $this>
     */
    public function image(): MorphOne
    {
        return $this->mediaOne('image');
    }
}
