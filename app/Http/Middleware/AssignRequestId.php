<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request a correlation id, echoed back in the X-Request-Id header
 * and attached to every log line written while handling it.
 *
 * Error responses surface the same id, so a report of "it failed" from the
 * frontend can be tied to exact log lines without guesswork.
 */
class AssignRequestId
{
    public const string HEADER = 'X-Request-Id';

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->resolveRequestId($request);

        $request->attributes->set('request_id', $requestId);
        $request->headers->set(self::HEADER, $requestId);

        Log::shareContext(['request_id' => $requestId]);

        $response = $next($request);

        $response->headers->set(self::HEADER, $requestId);

        return $response;
    }

    /**
     * Reuse the upstream id when a trusted proxy already assigned one, so a
     * single id spans the whole edge-to-application path.
     */
    protected function resolveRequestId(Request $request): string
    {
        $incoming = (string) $request->headers->get(self::HEADER, '');

        return preg_match('/^[A-Za-z0-9._-]{8,64}$/', $incoming) === 1
            ? $incoming
            : (string) Str::uuid();
    }
}
