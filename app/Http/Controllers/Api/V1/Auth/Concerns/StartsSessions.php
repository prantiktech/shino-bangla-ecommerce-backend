<?php

namespace App\Http\Controllers\Api\V1\Auth\Concerns;

use App\Exceptions\AccountInactiveException;
use App\Http\Resources\Api\V1\IssuedTokenResource;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use App\Services\Auth\Identifier;
use App\Services\Auth\IdentifierNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one response every way of signing in ends with: a bearer token and the
 * account it belongs to.
 */
trait StartsSessions
{
    /**
     * The normalised `login` field. Requests that reach this have already
     * passed {@see \App\Rules\ContactIdentifier}.
     *
     * @throws ValidationException
     */
    protected function identifier(Request $request): Identifier
    {
        $identifier = app(IdentifierNormalizer::class)->normalize($request->string('login')->toString());

        if ($identifier === null) {
            throw ValidationException::withMessages([
                'login' => ['Enter a valid email address or Bangladeshi mobile number.'],
            ]);
        }

        return $identifier;
    }

    /**
     * @throws AccountInactiveException
     */
    protected function startSession(User $user, ?string $deviceName, int $status = Response::HTTP_OK): JsonResponse
    {
        if (! $user->isActive()) {
            throw new AccountInactiveException;
        }

        $user->forceFill(['last_login_at' => now()])->save();

        $token = $user->issueAccessToken($deviceName);

        return response()->json([
            'data' => [
                'token' => new IssuedTokenResource($token),
                'user' => new UserResource($user->load('roles.permissions')),
            ],
        ], $status);
    }

    /**
     * The answer to a request that sent - or would have sent - a code.
     *
     * Identical whether or not an account exists, so it cannot be used to find
     * out who is registered.
     */
    protected function codeSent(Identifier $identifier, string $message, int $expiresInMinutes): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'data' => [
                'verification' => [
                    'channel' => $identifier->channel->value,
                    'destination' => $identifier->masked(),
                    'expires_in_minutes' => $expiresInMinutes,
                ],
            ],
        ], Response::HTTP_ACCEPTED);
    }
}
