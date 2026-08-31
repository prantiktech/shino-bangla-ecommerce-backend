<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * A rate limiter that runs *before* authentication.
 *
 * Laravel's default middleware priority deliberately places authentication
 * ahead of `throttle`, so that a limiter can key its buckets on the
 * authenticated user. The side effect is that a request which never
 * authenticates - a missing, malformed, expired or revoked bearer token -
 * short circuits with a 401 without the throttle ever being consulted.
 *
 * That leaves every protected endpoint open to unbounded credential probing,
 * with each attempt costing a token lookup in the database. This subclass
 * exists purely so it can be given its own slot in the priority list, ahead of
 * authentication; the behaviour is entirely inherited.
 *
 * @see \App\Providers\AppServiceProvider::configureRateLimiting() for the
 *      `guest` limiter this is normally used with.
 */
class ThrottleGuestRequests extends ThrottleRequests
{
    //
}
