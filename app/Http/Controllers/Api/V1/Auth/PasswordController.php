<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\UpdatePasswordRequest;
use Illuminate\Http\JsonResponse;
use Laravel\Sanctum\PersonalAccessToken;

class PasswordController extends Controller
{
    /**
     * Change the authenticated user's own password.
     *
     * Every other token is revoked, so an attacker who already holds a stolen
     * token loses it the moment the real owner changes their password. The
     * token making this request survives, so the caller is not signed out of
     * the device they are sitting at.
     */
    public function update(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        $user->forceFill([
            'password' => $request->string('password')->toString(),
        ])->save();

        $currentToken = $user->currentAccessToken();

        $user->tokens()
            ->when(
                $currentToken instanceof PersonalAccessToken,
                fn ($query) => $query->whereKeyNot($currentToken->getKey()),
            )
            ->delete();

        return response()->json([
            'message' => 'Your password has been changed. Other devices have been signed out.',
        ]);
    }
}
