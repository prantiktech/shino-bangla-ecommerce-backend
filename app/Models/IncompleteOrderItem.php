<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product in an incomplete order, as it was when the customer had it in
 * their cart or Buy Now form. Money in poisha.
 *
 * @property int $id
 * @property int $incomplete_order_id
 * @property int|null $product_id
 * @property int|null $product_variant_id
 * @property string $product_name
 * @property string|null $variant_label
 * @property string $sku
 * @property string|null $image_url
 * @property int $quantity
 * @property int $unit_price
 * @property int $line_total
 */
#[Fillable([
    'product_id', 'product_variant_id', 'product_name', 'variant_label', 'sku', 'image_url',
    'quantity', 'unit_price', 'line_total',
])]
class IncompleteOrderItem extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => 'integer',
            'line_total' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<IncompleteOrder, $this>
     */
    public function incompleteOrder(): BelongsTo
    {
        return $this->belongsTo(IncompleteOrder::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
