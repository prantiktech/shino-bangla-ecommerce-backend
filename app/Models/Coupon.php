<?php

namespace App\Models;

use App\Enums\CouponType;
use App\Models\Concerns\LogsAdminChanges;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A discount code. `value` is basis points for a percentage, poisha for a
 * fixed amount.
 *
 * @property int $id
 * @property string $code
 * @property CouponType $type
 * @property int $value
 * @property int|null $min_purchase
 * @property int|null $max_discount
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property int|null $usage_limit
 * @property int|null $per_user_limit
 * @property int $used_count
 * @property bool $is_active
 */
#[Fillable([
    'code', 'type', 'value', 'min_purchase', 'max_discount', 'starts_at', 'expires_at',
    'usage_limit', 'per_user_limit', 'is_active',
])]
class Coupon extends Model
{
    use LogsAdminChanges, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'used_count' => 0,
        'is_active' => true,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CouponType::class,
            'value' => 'integer',
            'min_purchase' => 'integer',
            'max_discount' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'usage_limit' => 'integer',
            'per_user_limit' => 'integer',
            'used_count' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return list<string>
     */
    protected function derivedAttributes(): array
    {
        return ['used_count'];
    }

    /**
     * @return HasMany<CouponRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }
}
