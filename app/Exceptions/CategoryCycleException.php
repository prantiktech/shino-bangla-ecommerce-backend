<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when a category would be moved beneath itself, which would detach
 * that branch from the tree.
 */
class CategoryCycleException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'A category cannot be moved inside itself or one of its own subcategories.',
            ErrorCode::CategoryCycle,
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
