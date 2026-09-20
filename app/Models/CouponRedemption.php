<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One use of a coupon. `phone` is kept as well as `user_id` so that a guest
 * who later registers, and a customer who checks out as a guest, are counted
 * as the same person for per-customer limits.
 *
 * @property int $id
 * @property int $coupon_id
 * @property int|null $order_id
 * @property int|null $user_id
 * @property string|null $phone
 * @property int $amount
 */
#[Fillable(['coupon_id', 'order_id', 'user_id', 'phone', 'amount'])]
class CouponRedemption extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }
}
