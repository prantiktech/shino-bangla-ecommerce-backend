<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a refund is asked for that cannot be made: the order was never
 * paid for online, or the amount is more than is left to give back.
 */
class RefundNotPossibleException extends ApiException
{
    public function __construct(string $message)
    {
        parent::__construct($message, ErrorCode::RefundNotPossible, Response::HTTP_CONFLICT);
    }
}
