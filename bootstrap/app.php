<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\CachePublicly;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\OptionalAuth;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottleGuestRequests;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum's stateful middleware is wired up now but stays inert while
        // SANCTUM_STATEFUL_DOMAINS is empty: no request matches, so every call
        // falls through to bearer token authentication. Moving the SPA onto
        // cookies later is therefore a .env change, not a code change.
        $middleware->statefulApi();

        $middleware->throttleApi('api');

        // Laravel's priority list puts authentication ahead of `throttle`, so a
        // request that fails to authenticate never reaches the API limiter.
        // This second limiter is given a slot before authentication, capping
        // what a caller can spend on 401s alone.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: ThrottleGuestRequests::class,
        );

        // Prepended, so these also wrap responses produced by the exception
        // handler - a 429 or a 401 gets its request id and security headers
        // just like a successful response does.
        $middleware->api(prepend: [
            AssignRequestId::class,
            ForceJsonResponse::class,
            SecurityHeaders::class,
            ThrottleGuestRequests::class.':guest',
        ]);

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'cache.public' => CachePublicly::class,
            'optional.auth' => OptionalAuth::class,
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        ApiExceptionRenderer::configure($exceptions);
    })->create();
