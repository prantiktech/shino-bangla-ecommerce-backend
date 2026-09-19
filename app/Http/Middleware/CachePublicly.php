<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets browsers and a CDN cache a response that is the same for every
 * anonymous visitor: the catalogue, the home page, store settings.
 *
 * Usage: `cache.public:{max-age},{s-maxage}`, in seconds. `s-maxage` is how
 * long a shared cache (a CDN) may keep it; browsers use `max-age`.
 *
 * Only anonymous requests are ever marked public. Once a caller is identified
 * the response may carry something that is theirs alone - and, when business
 * accounts arrive, prices that differ by customer group. A CDN that served one
 * group's prices to another would be a serious leak, so identified responses
 * keep the application-wide default of `no-store, private`.
 */
class CachePublicly
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $maxAge = '60', string $sharedMaxAge = '300'): Response
    {
        $response = $next($request);

        if (! $this->isAnonymous($request) || ! $response->isSuccessful() || $request->method() !== 'GET') {
            return $response;
        }

        $response->setPublic();
        $response->setMaxAge((int) $maxAge);
        $response->setSharedMaxAge((int) $sharedMaxAge);
        $response->headers->addCacheControlDirective('stale-while-revalidate', (string) (int) $sharedMaxAge);

        // A cache must key on these, or an identified caller's request could be
        // answered from - or stored into - the anonymous entry.
        $response->setVary(['Authorization', 'Cookie'], false);

        return $response;
    }

    /**
     * No bearer token and no session cookie.
     *
     * The cookie check matters once the SPA moves to cookie sessions: an
     * authenticated caller then sends no Authorization header at all.
     */
    protected function isAnonymous(Request $request): bool
    {
        return $request->bearerToken() === null
            && ! $request->cookies->has((string) config('session.cookie'));
    }
}
