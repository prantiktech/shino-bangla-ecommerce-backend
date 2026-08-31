<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Exceptions\PermissionEscalationException;
use App\Exceptions\ReservedRoleException;
use App\Exceptions\SelfModificationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreStaffRequest;
use App\Http\Requests\Api\V1\UpdateStaffRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back office accounts.
 *
 * A staff member is a user holding any role other than the shopper one. They
 * are created here by an administrator, who chooses the starting password and
 * passes it on; the holder can change it afterwards through the profile
 * endpoints, but is never forced to.
 *
 * Each staff member holds exactly one role, so assigning a role replaces
 * whatever they had before.
 */
class StaffController extends Controller
{
    /**
     * List the back office accounts.
     *
     * Requires `staff.view`. Shoppers are excluded: they are a different list,
     * reachable through the customers endpoints.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max((int) $request->integer('per_page', 25), 1), 100);

        $staff = User::query()
            ->whereKey($this->staffIds())
            ->with('roles.permissions')
            ->orderBy('name')
            ->paginate($perPage);

        return UserResource::collection($staff);
    }

    /**
     * The ids of every user holding a role other than the shopper one.
     *
     * Read off the pivot rather than through `whereHas`, for the same reason
     * the role listing counts holders that way: Spatie resolves a role's users
     * from the default guard, which `auth:sanctum` has switched out from under
     * it mid-request. See {@see User::permissionGuard()}.
     *
     * @return list<int>
     */
    protected function staffIds(): array
    {
        $staffRoleIds = Role::query()
            ->where('guard_name', User::permissionGuard())
            ->where('name', '!=', RoleName::Customer->value)
            ->pluck('id')
            ->all();

        if ($staffRoleIds === []) {
            return [];
        }

        $rows = DB::table((string) config('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->whereIn(app(PermissionRegistrar::class)->pivotRole, $staffRoleIds)
            ->distinct()
            ->pluck((string) config('permission.column_names.model_morph_key'));

        $ids = [];

        foreach ($rows as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * Create a staff account with a starting password and a role.
     *
     * Requires `staff.create`. The address is marked verified on creation: an
     * administrator typing in a colleague's address is the proof, and there is
     * nobody to click a confirmation link before the account is first used.
     */
    public function store(StoreStaffRequest $request): JsonResponse
    {
        $actor = $this->authenticatedUser($request);
        $role = $this->resolveAssignableRole($actor, $request->string('role')->toString());

        $user = DB::transaction(function () use ($request, $role): User {
            $user = User::create([
                'name' => $request->string('name')->toString(),
                'email' => $request->string('email')->toString(),
                'password' => $request->string('password')->toString(),
            ]);

            $user->forceFill([
                'email_verified_at' => now(),
                'is_active' => $request->boolean('is_active', true),
            ])->save();

            $user->syncRoles([$role]);

            return $user;
        });

        return UserResource::make($user->load('roles.permissions'))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * One staff account.
     *
     * Requires `staff.view`.
     */
    public function show(User $staff): UserResource
    {
        $this->guardAgainstShopper($staff);

        return new UserResource($staff->load('roles.permissions'));
    }

    /**
     * Update a staff account's details, role, password or active flag.
     *
     * Requires `staff.update`.
     */
    public function update(UpdateStaffRequest $request, User $staff): UserResource
    {
        $this->guardAgainstShopper($staff);

        $actor = $this->authenticatedUser($request);

        $this->guardAgainstSuperAdminTarget($actor, $staff);

        $role = $request->has('role')
            ? $this->resolveAssignableRole($actor, $request->string('role')->toString())
            : null;

        if ($actor->is($staff) && ($role !== null || $request->has('is_active'))) {
            throw new SelfModificationException('change the role or status of');
        }

        DB::transaction(function () use ($request, $staff, $role): void {
            $staff->fill($request->only('name', 'email'));

            if ($request->has('password')) {
                $staff->password = $request->string('password')->toString();
            }

            if ($request->has('is_active')) {
                $staff->is_active = $request->boolean('is_active');
            }

            $staff->save();

            if ($role !== null) {
                $staff->syncRoles([$role]);
            }
        });

        return new UserResource($staff->refresh()->load('roles.permissions'));
    }

    /**
     * Delete a staff account.
     *
     * Requires `staff.delete`. Their tokens go with them, so any session they
     * have open stops working on its next request.
     */
    public function destroy(Request $request, User $staff): JsonResponse
    {
        $this->guardAgainstShopper($staff);

        $actor = $this->authenticatedUser($request);

        if ($actor->is($staff)) {
            throw new SelfModificationException('delete');
        }

        $this->guardAgainstSuperAdminTarget($actor, $staff);

        DB::transaction(function () use ($staff): void {
            $staff->tokens()->delete();
            $staff->syncRoles([]);
            $staff->delete();
        });

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Resolve the role being assigned, refusing the ones this actor may not give.
     *
     * Three things are checked. Deciding what someone else may do is its own
     * capability, `roles.assign`, so holding `staff.update` alone lets you fix
     * a colleague's name but not widen their access. Only a super administrator
     * may create another one, otherwise `staff.create` would be a route to
     * unrestricted access. And nobody may hand out permissions they do not hold
     * themselves, which is the same rule the role editor applies.
     *
     * @throws AuthorizationException
     * @throws PermissionEscalationException
     * @throws ReservedRoleException
     */
    protected function resolveAssignableRole(User $actor, string $name): Role
    {
        if (! $actor->can(PermissionName::RolesAssign->value)) {
            throw new AuthorizationException;
        }

        /** @var Role $role */
        $role = Role::query()
            ->where('name', $name)
            ->where('guard_name', User::permissionGuard())
            ->firstOrFail();

        if ($name === RoleName::SuperAdmin->value && ! $actor->isSuperAdmin()) {
            throw new ReservedRoleException($name);
        }

        /** @var list<string> $granted */
        $granted = $role->permissions->pluck('name')->values()->all();

        $excess = $actor->permissionsBeyondOwn($granted);

        if ($excess !== []) {
            throw new PermissionEscalationException($excess);
        }

        return $role;
    }

    /**
     * A super administrator is only editable by another super administrator.
     *
     * @throws ReservedRoleException
     */
    protected function guardAgainstSuperAdminTarget(User $actor, User $staff): void
    {
        if ($staff->isSuperAdmin() && ! $actor->isSuperAdmin()) {
            throw new ReservedRoleException(RoleName::SuperAdmin->value);
        }
    }

    /**
     * The staff endpoints do not expose shoppers, so one addressed by id is a
     * 404 here rather than a 403: whether that account exists is none of the
     * caller's business on this route.
     */
    protected function guardAgainstShopper(User $staff): void
    {
        $staff->loadMissing('roles');

        if (! $staff->isStaff()) {
            abort(Response::HTTP_NOT_FOUND);
        }
    }
}
