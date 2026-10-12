<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when staff have blocked the order's mobile number or the address it
 * came from. The answer does not say which, or why.
 */
class CustomerBlockedException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'We cannot take orders from this number at the moment. Please contact us.',
            ErrorCode::CustomerBlocked,
            Response::HTTP_FORBIDDEN,
        );
    }
}
