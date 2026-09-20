<?php

namespace App\Http\Middleware;

use App\Exceptions\AccountInactiveException;
use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * For endpoints that serve customers and visitors alike - the cart, Buy Now,
 * order tracking.
 *
 * A request without a token carries on as a visitor. A request with one is
 * treated exactly as `auth:sanctum` would: an invalid token is refused rather
 * than quietly downgraded to a guest, since the caller believes they are
 * signed in, and a deactivated account is refused as everywhere else.
 */
class OptionalAuth
{
    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws AuthenticationException|AccountInactiveException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() === null) {
            return $next($request);
        }

        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        if (! $user->isActive()) {
            throw new AccountInactiveException;
        }

        // Make it the guard for the rest of the request, so permission checks
        // and $request->user() behave as on an authenticated route.
        Auth::shouldUse('sanctum');

        return $next($request);
    }
}
