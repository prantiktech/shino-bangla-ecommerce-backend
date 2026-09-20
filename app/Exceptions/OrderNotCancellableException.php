<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use App\Enums\OrderStatus;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a customer tries to cancel an order the shop has already begun
 * preparing. Staff can still cancel it, with `orders.cancel`.
 *
 * The property is `orderStatus`, not `status`: {@see ApiException} already
 * uses `status` for the HTTP status code.
 */
class OrderNotCancellableException extends ApiException
{
    public function __construct(public readonly ?OrderStatus $orderStatus = null)
    {
        parent::__construct(
            $orderStatus === null
                ? 'This order can no longer be cancelled here. Please contact us.'
                : "This order is already {$orderStatus->value} and can no longer be cancelled here. Please contact us.",
            ErrorCode::OrderNotCancellable,
            Response::HTTP_CONFLICT,
        );
    }
}
