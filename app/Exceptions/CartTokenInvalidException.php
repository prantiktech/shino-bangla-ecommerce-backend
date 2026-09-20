<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when an `X-Cart-Token` does not match a usable cart - it has been
 * merged into an account, checked out, or never existed. The frontend should
 * drop the token and start again.
 */
class CartTokenInvalidException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This cart is no longer available. Start a new one.',
            ErrorCode::CartTokenInvalid,
            Response::HTTP_NOT_FOUND,
        );
    }
}
