<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a one-time code is presented after its lifetime ran out.
 */
class OtpExpiredException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'That code has expired. Please request a new one.',
            ErrorCode::OtpExpired,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
