<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised once a code has been guessed wrongly too many times. The code is void
 * from then on, which is what makes a six digit code safe: an attacker gets a
 * handful of guesses out of a million per code sent.
 */
class OtpAttemptsExceededException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'Too many incorrect attempts. Please request a new code.',
            ErrorCode::OtpAttemptsExceeded,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
