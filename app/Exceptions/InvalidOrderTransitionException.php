<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when an order is asked to move somewhere it cannot go from where it
 * is - back from Delivered, or straight from Pending to Shipped.
 */
class InvalidOrderTransitionException extends ApiException
{
    public function __construct(public readonly OrderStatus $from, public readonly OrderStatus $to)
    {
        $allowed = implode(', ', array_map(
            static fn (OrderStatus $status): string => $status->value,
            $from->allowedNext(),
        ));

        parent::__construct(
            "An order that is {$from->value} cannot become {$to->value}."
                .($allowed === '' ? ' It is finished.' : " It can only become: {$allowed}."),
            ErrorCode::InvalidOrderTransition,
            Response::HTTP_CONFLICT,
        );
    }
}
