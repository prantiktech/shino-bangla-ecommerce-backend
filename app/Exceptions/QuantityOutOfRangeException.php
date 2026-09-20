<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a quantity is below what the item is sold in, or above what one
 * customer may take.
 */
class QuantityOutOfRangeException extends ApiException
{
    public function __construct(public readonly int $minimum, public readonly ?int $maximum)
    {
        $limit = $maximum === null ? '' : " and at most {$maximum}";

        parent::__construct(
            "This item is sold in quantities of at least {$minimum}{$limit}.",
            ErrorCode::QuantityOutOfRange,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
