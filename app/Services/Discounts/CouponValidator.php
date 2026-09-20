<?php

namespace App\Services\Discounts;

use App\Enums\CouponType;
use App\Exceptions\CouponExpiredException;
use App\Exceptions\CouponInvalidException;
use App\Exceptions\CouponMinimumNotMetException;
use App\Exceptions\CouponUsageExceededException;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\User;
use App\Services\Money\Money;

/**
 * Checks a coupon may be used, and works out what it takes off.
 *
 * A per-customer limit counts by account and by phone number together, so the
 * same person cannot use a one-per-customer code again by checking out as a
 * guest, or by registering afterwards.
 */
class CouponValidator
{
    /**
     * @throws CouponInvalidException|CouponExpiredException|CouponUsageExceededException|CouponMinimumNotMetException
     */
    public function validate(string $code, int $subtotal, ?User $user = null, ?string $phone = null): Coupon
    {
        $coupon = Coupon::query()->whereRaw('upper(code) = ?', [mb_strtoupper(trim($code))])->first();

        if ($coupon === null || ! $coupon->is_active) {
            throw new CouponInvalidException;
        }

        $now = now();

        if (($coupon->starts_at !== null && $coupon->starts_at->isAfter($now))
            || ($coupon->expires_at !== null && $coupon->expires_at->isBefore($now))) {
            throw new CouponExpiredException;
        }

        if ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
            throw new CouponUsageExceededException;
        }

        if ($coupon->per_user_limit !== null && $this->timesUsedBy($coupon, $user, $phone) >= $coupon->per_user_limit) {
            throw new CouponUsageExceededException;
        }

        if ($coupon->min_purchase !== null && $subtotal < $coupon->min_purchase) {
            throw new CouponMinimumNotMetException($coupon->min_purchase);
        }

        return $coupon;
    }

    /**
     * What the coupon takes off this subtotal, never more than the subtotal
     * itself and never more than its own cap.
     */
    public function discountFor(Coupon $coupon, int $subtotal): int
    {
        $discount = $coupon->type === CouponType::Percentage
            ? Money::percentOf($subtotal, $coupon->value)
            : $coupon->value;

        if ($coupon->max_discount !== null) {
            $discount = min($discount, $coupon->max_discount);
        }

        return min($discount, $subtotal);
    }

    /**
     * How often this customer has used the coupon, counting an account and a
     * phone number as the same person.
     */
    protected function timesUsedBy(Coupon $coupon, ?User $user, ?string $phone): int
    {
        $phone ??= $user?->phone;

        if ($user === null && $phone === null) {
            return 0;
        }

        return CouponRedemption::query()
            ->where('coupon_id', $coupon->id)
            ->where(static function ($query) use ($user, $phone): void {
                if ($user !== null) {
                    $query->orWhere('user_id', $user->id);
                }

                if ($phone !== null) {
                    $query->orWhere('phone', $phone);
                }
            })
            ->count();
    }
}
