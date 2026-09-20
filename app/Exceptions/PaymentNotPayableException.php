<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a payment is started for an order that cannot take one: it has
 * been paid for already, it was cancelled, or its payment window has closed.
 */
class PaymentNotPayableException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This order can no longer be paid for online. Please contact us.',
            ErrorCode::PaymentNotPayable,
            Response::HTTP_CONFLICT,
        );
    }
}
