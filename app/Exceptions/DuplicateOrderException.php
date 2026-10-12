<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when the same mobile number orders again inside the shop's
 * duplicate-order window. Says how long is left, so the shopper is not left
 * guessing.
 */
class DuplicateOrderException extends ApiException
{
    public function __construct(public readonly int $minutesLeft)
    {
        $wait = $minutesLeft === 1 ? '1 more minute' : "{$minutesLeft} more minutes";

        parent::__construct(
            "You placed an order with this number a few minutes ago. Please wait {$wait} before ordering again, or contact us.",
            ErrorCode::DuplicateOrder,
            Response::HTTP_CONFLICT,
        );
    }
}
