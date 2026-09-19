<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a code is requested for an address or number that was sent one
 * moments ago, or too many in the last hour. Every text message costs money,
 * and an unlimited resend button is a way to run up the bill or flood a
 * stranger's phone.
 *
 * Enforced per destination whether or not an account exists there, so the
 * cooldown itself reveals nothing.
 */
class OtpCooldownException extends ApiException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(
            "Please wait {$retryAfter} seconds before requesting another code.",
            ErrorCode::OtpCooldown,
            Response::HTTP_TOO_MANY_REQUESTS,
        );
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return ['Retry-After' => (string) $this->retryAfter];
    }
}
