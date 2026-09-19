<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use RuntimeException;
use Throwable;

/**
 * Base class for failures this application raises deliberately.
 *
 * Carrying the status and the {@see ErrorCode} on the exception keeps the
 * mapping next to the thing that fails, rather than in one ever growing match
 * statement in the renderer.
 */
abstract class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        protected ErrorCode $errorCode,
        protected int $status,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $status, $previous);
    }

    public function errorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * Extra response headers, such as `Retry-After` on a cooldown.
     *
     * @return array<string, string>
     */
    public function headers(): array
    {
        return [];
    }
}
