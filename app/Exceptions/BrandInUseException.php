<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when deleting a brand that products still carry.
 */
class BrandInUseException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This brand still has products. Move them to another brand first.',
            ErrorCode::BrandInUse,
            Response::HTTP_CONFLICT,
        );
    }
}
