<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the response hardening headers that make sense for a JSON API.
 *
 * The CSP here is deliberately the most restrictive one possible: an API
 * response is never a document, so nothing may be loaded or framed from it.
 * This matters because a JSON body reflected into a browser context is a
 * classic vector for content sniffing attacks.
 */
class SecurityHeaders
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cross-Origin-Resource-Policy' => 'same-site',
            'Permissions-Policy' => 'accelerometer=(), camera=(), geolocation=(), gyroscope=(), magnetometer=(), microphone=(), payment=(), usb=()',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; sandbox",
        ];

        if ($this->shouldSendStrictTransportSecurity($request)) {
            $maxAge = (int) config('security.hsts.max_age');

            $headers['Strict-Transport-Security'] = "max-age={$maxAge}; includeSubDomains";
        }

        foreach ($headers as $header => $value) {
            $response->headers->set($header, $value);
        }

        // API responses are personal until proven otherwise: a token, an order,
        // an address. Caching is opt-in, so a public catalogue endpoint that
        // sets its own `Cache-Control: public, max-age=...` keeps it.
        if (! $this->declaresItsOwnCaching($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        // PHP emits this one itself, from `expose_php`, so it is not in the
        // response bag and has to be dropped at the SAPI level. Guarded because
        // headers are already sent under some test and CLI runners.
        $response->headers->remove('X-Powered-By');

        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }

    /**
     * Whether the application deliberately declared how this response may be
     * cached.
     *
     * Symfony fills in a default `Cache-Control` on every response, so merely
     * checking that the header exists would never overwrite anything. These
     * directives are the ones only an author sets on purpose.
     */
    protected function declaresItsOwnCaching(Response $response): bool
    {
        foreach (['public', 'no-store', 'max-age', 's-maxage', 'immutable'] as $directive) {
            if ($response->headers->hasCacheControlDirective($directive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * HSTS is only meaningful, and only safe, over a secure connection.
     */
    protected function shouldSendStrictTransportSecurity(Request $request): bool
    {
        return (bool) config('security.hsts.enabled') && $request->isSecure();
    }
}
