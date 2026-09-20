<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an order, as it was when the order was placed. Money in poisha.
 *
 * @property int $id
 * @property int $order_id
 * @property int|null $product_id
 * @property int|null $product_variant_id
 * @property string $product_name
 * @property string|null $variant_label
 * @property string $sku
 * @property string|null $image_url
 * @property int $quantity
 * @property int $unit_price
 * @property int|null $compare_at
 * @property int|null $unit_cost
 * @property string $price_source
 * @property int $discount_amount
 * @property int $vat_rate_bp
 * @property int $vat_amount
 * @property int $line_total
 */
#[Fillable([
    'product_id', 'product_variant_id', 'product_name', 'variant_label', 'sku', 'image_url',
    'quantity', 'unit_price', 'compare_at', 'unit_cost', 'price_source',
    'discount_amount', 'vat_rate_bp', 'vat_amount', 'line_total',
])]
class OrderItem extends Model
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
            'compare_at' => 'integer',
            'unit_cost' => 'integer',
            'discount_amount' => 'integer',
            'vat_rate_bp' => 'integer',
            'vat_amount' => 'integer',
            'line_total' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The product as it is now, if it still exists - for a "buy again" link.
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
