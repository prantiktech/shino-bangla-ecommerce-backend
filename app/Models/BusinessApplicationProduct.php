<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product a buyer picked on a B2B request. `product_name` is the name at
 * the time of the request; `product_id` links to the product while it exists.
 *
 * @property int $id
 * @property int $business_application_id
 * @property int|null $product_id
 * @property string $product_name
 * @property int $position
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class BusinessApplicationProduct extends Model
{
    public const null UPDATED_AT = null;

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
