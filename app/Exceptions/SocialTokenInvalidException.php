<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a Google sign-in token cannot be verified: forged, expired, or
 * issued to a different application.
 */
class SocialTokenInvalidException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'Google sign-in could not be verified. Please try again.',
            ErrorCode::SocialTokenInvalid,
            Response::HTTP_UNAUTHORIZED,
        );
    }
}
