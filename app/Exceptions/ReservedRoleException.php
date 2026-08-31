<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a reserved role is edited, renamed or deleted.
 *
 * The application depends on "super-admin" and "customer" by name, so allowing
 * either to be re-cut through the API would let an operator lock themselves out
 * of their own store, or hand every shopper back office access.
 */
class ReservedRoleException extends ApiException
{
    public function __construct(string $role)
    {
        parent::__construct(
            "The {$role} role is managed by the application and cannot be changed.",
            ErrorCode::RoleReserved,
            Response::HTTP_FORBIDDEN,
        );
    }
}
