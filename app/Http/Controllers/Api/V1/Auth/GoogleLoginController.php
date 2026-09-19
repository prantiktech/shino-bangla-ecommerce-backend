<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\ActivityLogName;
use App\Http\Controllers\Api\V1\Auth\Concerns\StartsSessions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\GoogleLoginRequest;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\GoogleAccountLinker;
use App\Services\Auth\GoogleIdTokenVerifier;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class GoogleLoginController extends Controller
{
    use StartsSessions;

    /**
     * Sign in, or sign up, with Google.
     *
     * The frontend runs Google's sign-in button and posts the ID token it
     * receives. An existing account with the same email address is signed in
     * and linked to Google; otherwise a new account is created (`201`). A
     * Google account has no password until the user sets one.
     */
    public function __invoke(
        GoogleLoginRequest $request,
        GoogleIdTokenVerifier $verifier,
        GoogleAccountLinker $linker,
        AuditLogger $audit,
    ): JsonResponse {
        $identity = $verifier->verify($request->string('id_token')->toString());

        $user = $linker->resolve($identity);

        $audit->record(ActivityLogName::Account, 'google_login', 'Signed in with Google', subject: $user, causer: $user);

        return $this->startSession(
            $user,
            $request->string('device_name')->toString(),
            $user->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }
}
