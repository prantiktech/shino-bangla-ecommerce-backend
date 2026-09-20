<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when the gateway will not open a payment session. The order survives:
 * the shopper can try again, or the shop can take cash instead.
 */
class PaymentSessionFailedException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'The payment gateway is not responding. Please try again in a moment.',
            ErrorCode::PaymentSessionFailed,
            Response::HTTP_SERVICE_UNAVAILABLE,
        );
    }
}
