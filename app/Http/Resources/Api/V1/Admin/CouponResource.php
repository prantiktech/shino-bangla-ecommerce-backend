<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Enums\CouponType;
use App\Models\Coupon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A discount code. `value` is basis points for a percentage (1000 = 10%) and
 * poisha for a fixed amount.
 *
 * @mixin Coupon
 */
class CouponResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $now = now();

        return [
            'id' => $this->id,
            'code' => $this->code,
            'type' => $this->type->value,
            'value' => $this->value,
            'min_purchase' => $this->min_purchase,
            'max_discount' => $this->max_discount,
            'starts_at' => $this->starts_at?->toAtomString(),
            'expires_at' => $this->expires_at?->toAtomString(),
            'usage_limit' => $this->usage_limit,
            'per_user_limit' => $this->per_user_limit,
            'used_count' => $this->used_count,
            'redemptions_count' => $this->whenCounted('redemptions'),
            'is_active' => $this->is_active,
            'status' => match (true) {
                ! $this->is_active => 'inactive',
                $this->starts_at !== null && $this->starts_at->isAfter($now) => 'scheduled',
                $this->expires_at !== null && $this->expires_at->isBefore($now) => 'expired',
                $this->usage_limit !== null && $this->used_count >= $this->usage_limit => 'used_up',
                default => 'active',
            },
            'summary' => $this->type === CouponType::Percentage
                ? ($this->value / 100).'% off'
                : '৳'.number_format($this->value / 100, 2).' off',
            'created_at' => $this->created_at?->toAtomString(),
        ];
    }
}
