<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a coupon has hit its total limit, or this customer has used itn * as often as they may.
 */
class CouponUsageExceededException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'That code has already been used as many times as it may be.',
            ErrorCode::CouponUsageExceeded,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
