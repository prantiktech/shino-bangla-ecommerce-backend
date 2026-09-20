<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a coupon is presented outside the dates it runs between.
 */
class CouponExpiredException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'That code has expired.',
            ErrorCode::CouponExpired,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
