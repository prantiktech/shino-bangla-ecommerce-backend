<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a one-time code does not match. Also raised when no code was
 * ever issued to that address, so the answer never reveals whether an account
 * exists.
 */
class OtpInvalidException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'That code is not correct.',
            ErrorCode::OtpInvalid,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
