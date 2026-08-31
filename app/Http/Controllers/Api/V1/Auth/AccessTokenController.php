<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AccessTokenResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class AccessTokenController extends Controller
{
    /**
     * List the tokens the authenticated user holds, newest first.
     *
     * This is what a "signed in devices" screen is built from.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $tokens = $this->authenticatedUser($request)
            ->tokens()
            ->latest()
            ->get();

        return AccessTokenResource::collection($tokens);
    }

    /**
     * Revoke one of the authenticated user's tokens.
     *
     * The query is scoped to the caller's own tokens, so passing another user's
     * token id is a 404 rather than a way to sign somebody else out.
     */
    public function destroy(Request $request, string $token): Response
    {
        $this->authenticatedUser($request)
            ->tokens()
            ->whereKey($token)
            ->firstOrFail()
            ->delete();

        return response()->noContent();
    }
}
