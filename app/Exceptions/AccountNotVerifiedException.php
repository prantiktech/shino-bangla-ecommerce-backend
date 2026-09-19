<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised at sign-in when the password is correct but the account never
 * confirmed its email address or phone number.
 *
 * Only raised after the password check succeeds, so it reveals nothing to
 * someone who does not already know the password. A fresh code has been sent;
 * the frontend should move to its code entry screen.
 */
class AccountNotVerifiedException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'Please verify your account. We have sent you a code.',
            ErrorCode::AccountNotVerified,
            Response::HTTP_FORBIDDEN,
        );
    }
}
