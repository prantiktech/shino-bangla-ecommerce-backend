<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when staff ask the fraud-check provider and there is none connected,
 * or it did not answer.
 */
class FraudCheckUnavailableException extends ApiException
{
    public function __construct(string $message = 'No fraud-check provider is connected yet. The shop\'s own delivery history is shown instead.')
    {
        parent::__construct($message, ErrorCode::FraudCheckUnavailable, Response::HTTP_SERVICE_UNAVAILABLE);
    }
}
