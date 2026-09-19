<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Raised when an upload passes the type check but cannot be decoded as an
 * image - a truncated file, or one whose extension lies about its contents.
 */
class MediaInvalidException extends ApiException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            'The file could not be read as an image.',
            ErrorCode::MediaInvalid,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            $previous,
        );
    }
}
