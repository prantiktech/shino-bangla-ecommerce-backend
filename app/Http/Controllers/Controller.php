<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * The user behind the current request.
     *
     * Every caller of this sits behind `auth:sanctum`, so the user is always
     * there in practice. Resolving it through this helper rather than trusting
     * `$request->user()` turns the impossible case into the 401 it should be,
     * instead of a TypeError several lines later.
     *
     * @throws AuthenticationException
     */
    protected function authenticatedUser(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }

    /**
     * The page size a list endpoint was asked for: `per_page`, 25 by
     * default, never more than 100.
     */
    protected function perPage(Request $request): int
    {
        return min(max($request->integer('per_page', 25), 1), 100);
    }
}
