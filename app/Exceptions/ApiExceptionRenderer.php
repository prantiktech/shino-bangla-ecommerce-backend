<?php

namespace App\Exceptions;

use App\Enums\ErrorCode;
use App\Http\Middleware\AssignRequestId;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Renders every failure as one predictable JSON shape:
 *
 *     {
 *       "message":    "Human readable, may change or be translated.",
 *       "code":       "MACHINE_READABLE_AND_STABLE",
 *       "request_id": "correlates with the server logs",
 *       "errors":     { "field": ["..."] }   // validation failures only
 *     }
 *
 * The frontend branches on `code`. Internal details - exception class, file,
 * line, stack trace - are attached only when APP_DEBUG is on, so a production
 * deployment can never leak them through an unhandled exception.
 */
class ApiExceptionRenderer
{
    /**
     * Wire this renderer into the application's exception handling.
     */
    public static function configure(Exceptions $exceptions): void
    {
        $renderer = new self;

        $exceptions->shouldRenderJsonWhen(
            static fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );

        // Never flash a credential back into the session on a failed request.
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation']);

        $exceptions->render(
            static fn (Throwable $e, Request $request): ?JsonResponse => $renderer->render($e, $request),
        );
    }

    /**
     * Build the JSON response for an exception, or null to let Laravel handle
     * it (non-API requests such as the docs UI and the health check).
     */
    public function render(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*') && ! $request->expectsJson()) {
            return null;
        }

        [$status, $code, $message] = $this->describe($e);

        $payload = [
            'message' => $message,
            'code' => $code->value,
        ];

        if ($requestId = $request->attributes->get('request_id')) {
            $payload['request_id'] = $requestId;
        }

        if ($e instanceof ValidationException) {
            $payload['errors'] = $e->errors();
        } elseif ($e instanceof ApiException && $e->errors() !== []) {
            $payload['errors'] = $e->errors();
        }

        if (config('app.debug') && $status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            $payload['debug'] = [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => array_slice($e->getTrace(), 0, 15),
            ];
        }

        return new JsonResponse($payload, $status, $this->headersFor($e, $request));
    }

    /**
     * Map an exception onto the status, machine code and safe message.
     *
     * @return array{0: int, 1: ErrorCode, 2: string}
     */
    protected function describe(Throwable $e): array
    {
        return match (true) {
            $e instanceof ApiException => [$e->status(), $e->errorCode(), $e->getMessage()],

            $e instanceof ValidationException => [
                $e->status,
                ErrorCode::ValidationFailed,
                $e->getMessage(),
            ],

            $e instanceof AuthenticationException => [
                Response::HTTP_UNAUTHORIZED,
                ErrorCode::Unauthenticated,
                'Authentication is required to access this resource.',
            ],

            $e instanceof AuthorizationException,
            $e instanceof AccessDeniedHttpException => [
                Response::HTTP_FORBIDDEN,
                ErrorCode::Forbidden,
                'You are not authorised to perform this action.',
            ],

            $e instanceof ModelNotFoundException,
            $e instanceof NotFoundHttpException => [
                Response::HTTP_NOT_FOUND,
                ErrorCode::NotFound,
                'The requested resource was not found.',
            ],

            $e instanceof MethodNotAllowedHttpException => [
                Response::HTTP_METHOD_NOT_ALLOWED,
                ErrorCode::MethodNotAllowed,
                'This method is not supported for this endpoint.',
            ],

            $e instanceof TooManyRequestsHttpException => [
                Response::HTTP_TOO_MANY_REQUESTS,
                ErrorCode::TooManyRequests,
                'Too many requests. Please slow down and try again shortly.',
            ],

            $e instanceof HttpExceptionInterface => [
                $e->getStatusCode(),
                $this->codeForStatus($e->getStatusCode()),
                $this->messageForHttpException($e),
            ],

            default => [
                Response::HTTP_INTERNAL_SERVER_ERROR,
                ErrorCode::ServerError,
                'An unexpected error occurred.',
            ],
        };
    }

    /**
     * A generic HTTP exception carries an author-written message worth keeping,
     * but an empty one must not become an empty response body.
     */
    protected function messageForHttpException(HttpExceptionInterface&Throwable $e): string
    {
        $message = trim($e->getMessage());

        return $message !== ''
            ? $message
            : (Response::$statusTexts[$e->getStatusCode()] ?? 'Request failed.');
    }

    protected function codeForStatus(int $status): ErrorCode
    {
        return match ($status) {
            Response::HTTP_UNAUTHORIZED => ErrorCode::Unauthenticated,
            Response::HTTP_FORBIDDEN => ErrorCode::Forbidden,
            Response::HTTP_NOT_FOUND => ErrorCode::NotFound,
            Response::HTTP_METHOD_NOT_ALLOWED => ErrorCode::MethodNotAllowed,
            Response::HTTP_CONFLICT => ErrorCode::Conflict,
            Response::HTTP_REQUEST_ENTITY_TOO_LARGE => ErrorCode::PayloadTooLarge,
            Response::HTTP_UNSUPPORTED_MEDIA_TYPE => ErrorCode::UnsupportedMediaType,
            Response::HTTP_TOO_MANY_REQUESTS => ErrorCode::TooManyRequests,
            Response::HTTP_SERVICE_UNAVAILABLE => ErrorCode::ServiceUnavailable,
            default => $status >= Response::HTTP_INTERNAL_SERVER_ERROR
                ? ErrorCode::ServerError
                : ErrorCode::BadRequest,
        };
    }

    /**
     * Preserve headers the framework attached to the exception, most notably
     * Retry-After and the rate limit counters on a throttled request.
     *
     * @return array<string, string>
     */
    protected function headersFor(Throwable $e, Request $request): array
    {
        $headers = match (true) {
            $e instanceof HttpExceptionInterface => $e->getHeaders(),
            $e instanceof ApiException => $e->headers(),
            default => [],
        };

        if ($requestId = $request->attributes->get('request_id')) {
            $headers[AssignRequestId::HEADER] = $requestId;
        }

        return $headers;
    }
}
