<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a cart. `price_at_add` is what the item cost when it was added,
 * so a price change can be pointed out rather than applied silently.
 *
 * @property int $id
 * @property int $cart_id
 * @property int $product_variant_id
 * @property int $quantity
 * @property bool $saved_for_later
 * @property int $price_at_add
 */
#[Fillable(['product_variant_id', 'quantity', 'saved_for_later', 'price_at_add'])]
class CartItem extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = ['saved_for_later' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'saved_for_later' => 'boolean',
            'price_at_add' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Cart, $this>
     */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    /**
     * @return BelongsTo<ProductVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
