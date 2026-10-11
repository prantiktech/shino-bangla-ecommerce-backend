<?php

namespace App\Exceptions;

use App\Enums\CourierName;
use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a courier is asked for something while it is switched off, or
 * before the owner has entered the keys it needs.
 */
class CourierUnavailableException extends ApiException
{
    public function __construct(CourierName $courier, string $reason = 'is not switched on')
    {
        parent::__construct(
            "{$courier->label()} {$reason}. It can be set up under Couriers in the back office.",
            ErrorCode::CourierUnavailable,
            Response::HTTP_CONFLICT,
        );
    }
}
