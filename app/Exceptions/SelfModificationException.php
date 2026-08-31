<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a staff member deletes, deactivates or re-roles their own account
 * through the staff endpoints.
 *
 * The profile endpoints are the supported way to change your own details. This
 * exists so that an administrator cannot remove their own access by accident
 * and leave the store with nobody who can restore it.
 */
class SelfModificationException extends ApiException
{
    public function __construct(string $action)
    {
        parent::__construct(
            "You cannot {$action} your own account.",
            ErrorCode::SelfModification,
            Response::HTTP_FORBIDDEN,
        );
    }
}
