<?php

namespace App\Exceptions;

use App\Enums\CourierName;
use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a courier refuses a request or cannot be reached.
 *
 * The courier's own explanation is passed on when it gave one - "invalid
 * phone number", "wrong credentials" - because that is what staff need to fix
 * it. Nothing else from the courier's answer is, since it may echo the keys.
 */
class CourierRequestFailedException extends ApiException
{
    /**
     * @param  int|null  $courierStatus  the HTTP status the courier answered with, if it answered
     */
    public function __construct(CourierName $courier, ?string $reason = null, public readonly ?int $courierStatus = null)
    {
        $reason = $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, 300);

        parent::__construct(
            $reason === null
                ? "{$courier->label()} did not answer. Try again in a minute."
                : "{$courier->label()} refused the request: {$reason}",
            ErrorCode::CourierRequestFailed,
            Response::HTTP_BAD_GATEWAY,
        );
    }
}
