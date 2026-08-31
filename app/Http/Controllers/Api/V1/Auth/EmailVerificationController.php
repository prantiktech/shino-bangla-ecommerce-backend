<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class EmailVerificationController extends Controller
{
    /**
     * Confirm an email address from a signed link.
     *
     * This endpoint is deliberately not behind `auth`: the signed URL is itself
     * the proof, so the link still works when it is opened on a phone that has
     * never signed in. The `signed` middleware validates the HMAC, and the hash
     * segment additionally pins the link to the address it was issued for, so a
     * later address change silently invalidates any link still in an inbox.
     */
    public function verify(Request $request, string $id, string $hash): JsonResponse
    {
        $user = User::query()->findOrFail($id);

        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            throw new AccessDeniedHttpException('This verification link is no longer valid.');
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'This email address is already verified.']);
        }

        $user->markEmailAsVerified();

        event(new Verified($user));

        return response()->json(['message' => 'Email address verified.']);
    }

    /**
     * Send another verification mail to the authenticated user.
     */
    public function resend(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        // The same answer either way: whether an address is already verified is
        // not something an endpoint needs to disclose.
        return response()->json(['message' => 'If the address still needs verifying, a new link is on its way.']);
    }
}
