<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when no delivery zone covers the address, and no default zone is set.
 */
class ShippingUnavailableException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'We do not deliver to that area yet.',
            ErrorCode::ShippingUnavailable,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
