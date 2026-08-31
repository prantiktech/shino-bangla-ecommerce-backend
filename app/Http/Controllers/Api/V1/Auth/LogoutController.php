<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

class LogoutController extends Controller
{
    /**
     * Revoke the token used to make this request.
     *
     * Other devices stay signed in.
     */
    public function destroy(Request $request): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }

    /**
     * Revoke every token this user holds, signing out all their devices.
     *
     * This is the button to press after a lost laptop or a suspected leak.
     */
    public function destroyAll(Request $request): Response
    {
        $request->user()?->tokens()->delete();

        return response()->noContent();
    }
}
