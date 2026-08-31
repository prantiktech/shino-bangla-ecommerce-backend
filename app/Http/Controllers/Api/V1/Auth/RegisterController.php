<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\RegisterRequest;
use App\Http\Resources\Api\V1\IssuedTokenResource;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class RegisterController extends Controller
{
    /**
     * Register a shopper account.
     *
     * Staff accounts are never self service: they are created from the back
     * office by someone holding `staff.create`. Everyone who signs up here gets
     * the customer role, which carries no permissions at all.
     */
    public function __invoke(RegisterRequest $request): JsonResponse
    {
        $user = DB::transaction(function () use ($request): User {
            $user = User::create([
                'name' => $request->string('name')->toString(),
                'email' => $request->string('email')->toString(),
                'password' => $request->string('password')->toString(),
            ]);

            $user->assignRole(RoleName::Customer->value);

            return $user;
        });

        // Dispatches the verification mail via Laravel's SendEmailVerificationNotification listener.
        event(new Registered($user));

        $token = $user->issueAccessToken($request->string('device_name')->toString());

        return response()->json([
            'data' => [
                'token' => new IssuedTokenResource($token),
                'user' => new UserResource($user->load('roles.permissions')),
            ],
        ], Response::HTTP_CREATED);
    }
}
