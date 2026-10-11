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
    /**
     * @param  list<OrderStatus>|null  $allowed  where the order may go, when it
     *                                           differs from what its status allows
     */
    public function __construct(public readonly OrderStatus $from, public readonly OrderStatus $to, ?array $allowed = null)
    {
        $allowed = implode(', ', array_map(
            static fn (OrderStatus $status): string => $status->value,
            $allowed ?? $from->allowedNext(),
        ));

        parent::__construct(
            "An order that is {$from->value} cannot become {$to->value}."
                .($allowed === '' ? ' It is finished.' : " It can only become: {$allowed}."),
            ErrorCode::InvalidOrderTransition,
            Response::HTTP_CONFLICT,
        );
    }
}
