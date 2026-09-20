<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised at checkout when nothing in the cart can be bought - it is empty, orn * everything in it has sold out or been taken off sale.
 */
class EmptyCartException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'There is nothing in your cart to order.',
            ErrorCode::EmptyCart,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
