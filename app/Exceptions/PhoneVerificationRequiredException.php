<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when mobile number verification is on and an order arrives without
 * a code for its number. The checkout asks for one at
 * `POST /orders/phone-code` and sends it back as `phone_code`.
 */
class PhoneVerificationRequiredException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'Confirm your mobile number: enter the code we sent to it, or ask for one.',
            ErrorCode::PhoneVerificationRequired,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
