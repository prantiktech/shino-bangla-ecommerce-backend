<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when an `Idempotency-Key` that already placed an order is sent again
 * with a different order.
 *
 * Retrying the same request returns the original order instead, which is what
 * makes a retry after a dropped connection safe.
 */
class IdempotencyConflictException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This request key has already been used for a different order.',
            ErrorCode::IdempotencyConflict,
            Response::HTTP_CONFLICT,
        );
    }
}
