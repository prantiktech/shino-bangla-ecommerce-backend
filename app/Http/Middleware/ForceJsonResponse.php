<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guarantees that the API answers in JSON, whatever the client asks for.
 *
 * Without this, a client that omits or fumbles its Accept header receives
 * Laravel's HTML error pages for 401/404/500 responses, which is both useless
 * to a TypeScript client and a small information leak when debug is left on.
 */
class ForceJsonResponse
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
