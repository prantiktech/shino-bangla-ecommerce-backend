<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when something is added to a cart that is no longer on sale - hidden,n * deleted, or a variant switched off.
 */
class VariantUnavailableException extends ApiException
{
    public function __construct(?string $message = null)
    {
        parent::__construct(
            $message ?? 'That item is no longer available.',
            ErrorCode::VariantUnavailable,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
