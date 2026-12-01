<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when staff complete an incomplete order that has already become an
 * order - a second click, or a colleague (or the customer) got there first.
 */
class IncompleteOrderConvertedException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This incomplete order has already become an order.',
            ErrorCode::IncompleteOrderConverted,
            Response::HTTP_CONFLICT,
        );
    }
}
