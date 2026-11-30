<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a deactivated account presents otherwise valid credentials.
 */
class AccountInactiveException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This account has been deactivated by the admin. Please contact us.',
            ErrorCode::AccountInactive,
            Response::HTTP_FORBIDDEN,
        );
    }
}
