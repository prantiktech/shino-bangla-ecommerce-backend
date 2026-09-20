<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use App\Services\Money\Money;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when an order is below the coupon's minimum purchase. The message
 * says the minimum, so the shopper can decide whether to add more.
 */
class CouponMinimumNotMetException extends ApiException
{
    public function __construct(public readonly int $minimumPurchase)
    {
        $taka = Money::toTaka($minimumPurchase);

        parent::__construct(
            "This code needs an order of at least ৳{$taka}.",
            ErrorCode::CouponMinimumNotMet,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
