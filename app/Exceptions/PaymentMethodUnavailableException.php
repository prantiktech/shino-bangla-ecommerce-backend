<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when an order asks for a payment method the shop has switched off.
 */
class PaymentMethodUnavailableException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'That way of paying is not available.',
            ErrorCode::PaymentMethodUnavailable,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
