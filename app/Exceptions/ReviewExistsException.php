<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a customer reviews a product they have already reviewed. Their
 * existing review is the one to change.
 */
class ReviewExistsException extends ApiException
{
    public function __construct(public readonly int $reviewId)
    {
        parent::__construct(
            'You have already reviewed this product. You can change your review while it is waiting for approval.',
            ErrorCode::ReviewExists,
            Response::HTTP_CONFLICT,
        );
    }
}
