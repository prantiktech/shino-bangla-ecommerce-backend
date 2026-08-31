<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a role that staff still hold is deleted.
 *
 * Deleting it would strip those accounts of every permission without saying so,
 * so the caller is told to reassign the holders first.
 */
class RoleInUseException extends ApiException
{
    public function __construct(int $holders)
    {
        $noun = $holders === 1 ? 'staff member is' : 'staff members are';

        parent::__construct(
            "This role cannot be deleted while {$holders} {$noun} assigned to it.",
            ErrorCode::RoleInUse,
            Response::HTTP_CONFLICT,
        );
    }
}
