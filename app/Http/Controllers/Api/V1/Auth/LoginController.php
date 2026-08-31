<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Exceptions\AccountInactiveException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Resources\Api\V1\IssuedTokenResource;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    /**
     * A valid bcrypt hash of a value nobody knows.
     *
     * An unknown address is still checked against this, so that answering
     * "no such user" costs the same wall clock time as answering "wrong
     * password". Without it, response timing alone reveals which addresses are
     * registered.
     */
    private const string DUMMY_HASH = '$2y$12$pEgAQkPsB91HiWr3IksUa.DxiOnXrSkMnrv17Jv96NMZdDTjxPzoG';

    /**
     * Exchange credentials for a bearer token.
     *
     * @throws ValidationException|AccountInactiveException
     */
    public function __invoke(LoginRequest $request): JsonResponse
    {
        $email = $request->string('email')->toString();

        $user = User::query()->where('email', $email)->first();

        // Always run the hash comparison, even for an unknown address, so that
        // both outcomes take the same time.
        $passwordMatches = Hash::check(
            $request->string('password')->toString(),
            $user === null ? self::DUMMY_HASH : $user->password,
        );

        if ($user === null || ! $passwordMatches) {
            Log::info('Failed login attempt.', [
                'email' => $email,
                'ip' => $request->ip(),
            ]);

            // One message for both "no such account" and "wrong password", so a
            // caller cannot enumerate registered addresses.
            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }

        if (! $user->isActive()) {
            throw new AccountInactiveException;
        }

        $user->forceFill(['last_login_at' => now()])->save();

        $token = $user->issueAccessToken($request->string('device_name')->toString());

        return response()->json([
            'data' => [
                'token' => new IssuedTokenResource($token),
                'user' => new UserResource($user->load('roles.permissions')),
            ],
        ]);
    }
}
