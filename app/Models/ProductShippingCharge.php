<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product's own delivery charge in one zone, used in place of the zone's
 * normal rate for that product. Money in poisha.
 *
 * @property int $id
 * @property int $product_id
 * @property int $shipping_zone_id
 * @property int $charge
 */
#[Fillable(['shipping_zone_id', 'charge'])]
class ProductShippingCharge extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
            'shipping_zone_id' => 'integer',
            'charge' => 'integer',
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
     * @return BelongsTo<ShippingZone, $this>
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(ShippingZone::class, 'shipping_zone_id');
    }
}
