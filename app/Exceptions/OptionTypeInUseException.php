<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when deleting an option type (Size, Weight...) that products still
 * offer.
 */
class OptionTypeInUseException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This option is still used by products and cannot be deleted.',
            ErrorCode::OptionTypeInUse,
            Response::HTTP_CONFLICT,
        );
    }
}
