<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a coupon code does not exist or has been switched off. The samen * answer either way: which codes exist is not something to disclose.
 */
class CouponInvalidException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'That code is not valid.',
            ErrorCode::CouponInvalid,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
