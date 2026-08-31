<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a role is given a permission its author does not hold.
 *
 * Without this, anyone trusted with `roles.create` could mint a role carrying
 * every permission in the catalogue and assign it to themselves, which would
 * make that one permission equivalent to super administrator.
 */
class PermissionEscalationException extends ApiException
{
    /**
     * @param  list<string>  $permissions
     */
    public function __construct(array $permissions)
    {
        parent::__construct(
            'You cannot grant permissions you do not hold yourself: '.implode(', ', $permissions).'.',
            ErrorCode::PermissionEscalation,
            Response::HTTP_FORBIDDEN,
        );
    }
}
