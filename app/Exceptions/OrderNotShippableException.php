<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when an order is sent to a courier before it is packed, or after it
 * has already been booked with one.
 */
class OrderNotShippableException extends ApiException
{
    public function __construct(string $message)
    {
        parent::__construct($message, ErrorCode::OrderNotShippable, Response::HTTP_CONFLICT);
    }
}
