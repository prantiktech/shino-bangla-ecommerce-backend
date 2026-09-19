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
     * Update the authenticated user's own name.
     *
     * Email address and mobile number are changed through `POST /me/contact`,
     * which proves the new one with a code before switching to it.
     */
    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $this->authenticatedUser($request);

        $user->fill($request->only('name'))->save();

        return new UserResource($user->load('roles.permissions'));
    }
}
