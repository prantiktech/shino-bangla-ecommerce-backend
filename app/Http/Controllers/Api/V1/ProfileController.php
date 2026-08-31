<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\Api\V1\UserResource;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    /**
     * The authenticated user, with their roles and effective permissions.
     *
     * The frontend calls this on boot to decide which parts of the back office
     * to render, so the permission set is always included here.
     */
    public function show(Request $request): UserResource
    {
        return new UserResource(
            $this->authenticatedUser($request)->load('roles.permissions')
        );
    }

    /**
     * Update the authenticated user's own name or email address.
     *
     * Changing the address un-verifies it and sends a fresh verification mail:
     * an unproven address must never inherit the trust of the proven one.
     */
    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $this->authenticatedUser($request);
        $newEmail = $request->string('email')->toString();

        $emailChanged = $request->has('email') && $newEmail !== $user->email;

        $user->fill($request->only('name', 'email'));

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        return new UserResource($user->load('roles.permissions'));
    }
}
