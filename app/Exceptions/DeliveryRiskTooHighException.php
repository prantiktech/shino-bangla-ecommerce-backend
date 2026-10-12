<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when courier protection is on and too many of this number's parcels
 * came back undelivered. Staff can let the customer through by marking the
 * number trusted.
 */
class DeliveryRiskTooHighException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'We cannot take this order: too many earlier parcels to this number were not received. Please contact us.',
            ErrorCode::DeliveryRiskTooHigh,
            Response::HTTP_FORBIDDEN,
        );
    }
}
