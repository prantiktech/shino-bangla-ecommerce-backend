<?php

namespace App\Http\Middleware;

use App\Exceptions\AccountInactiveException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects requests from a deactivated account.
 *
 * Checking on every request rather than only at sign in means revoking a staff
 * member's access is immediate, even though they may be holding a long lived
 * bearer token that has not yet expired.
 */
class EnsureUserIsActive
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     *
     * @throws AccountInactiveException
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user !== null && ! $user->isActive()) {
            throw new AccountInactiveException;
        }

        return $next($request);
    }
}
