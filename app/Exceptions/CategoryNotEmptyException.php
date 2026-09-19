<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use Symfony\Component\HttpFoundation\Response;

/**
 * Raised when deleting a category that still has subcategories or products,
 * which would otherwise be left without a place in the catalogue.
 */
class CategoryNotEmptyException extends ApiException
{
    public function __construct()
    {
        parent::__construct(
            'This category still has subcategories or products. Move or delete them first.',
            ErrorCode::CategoryNotEmpty,
            Response::HTTP_CONFLICT,
        );
    }
}
