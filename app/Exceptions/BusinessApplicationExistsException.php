<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a mobile number that already has an application being dealt
 * with applies again.
 */
class BusinessApplicationExistsException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'An application from this mobile number is already being reviewed. We will be in touch.',
            ErrorCode::BusinessApplicationExists,
            Response::HTTP_CONFLICT,
        );
    }
}
