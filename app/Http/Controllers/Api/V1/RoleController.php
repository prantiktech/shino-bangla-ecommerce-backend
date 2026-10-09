<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ActivityLogName;
use App\Enums\RoleName;
use App\Exceptions\PermissionEscalationException;
use App\Exceptions\ReservedRoleException;
use App\Exceptions\RoleInUseException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreRoleRequest;
use App\Http\Requests\Api\V1\UpdateRoleRequest;
use App\Http\Resources\Api\V1\RoleResource;
use App\Models\Role;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff roles, as built by the store owner in the back office.
 *
 * Roles are data here, not configuration: nothing in this application checks
 * for one by name except the two {@see RoleName} reserves for itself, which is
 * what makes it safe to let an operator invent, rename and delete the rest.
 */
class RoleController extends Controller
{
    public function __construct(protected AuditLogger $audit) {}

    /**
     * List every role, with its permissions and how many staff hold it.
     *
     * Requires `roles.view`.
     */
    public function index(): AnonymousResourceCollection
    {
        $roles = Role::query()
            ->with('permissions')
            ->orderBy('name')
            ->get();

        $holders = $this->holderCounts($roles->modelKeys());

        $roles->each(static function (Role $role) use ($holders): void {
            $role->setAttribute('users_count', $holders[(int) $role->getKey()] ?? 0);
        });

        return RoleResource::collection($roles);
    }

    /**
     * Create a role granting the given permissions.
     *
     * Requires `roles.create`.
     */
    public function store(StoreRoleRequest $request): JsonResponse
    {
        /** @var list<string> $permissions */
        $permissions = $request->validated('permissions');

        $actor = $this->authenticatedUser($request);

        $this->guardAgainstEscalation($actor, $permissions);

        $role = DB::transaction(function () use ($request, $permissions, $actor): Role {
            $role = Role::query()->create([
                'name' => $request->string('name')->toString(),
                'guard_name' => User::permissionGuard(),
            ]);

            $role->syncPermissions($permissions);

            $this->audit->record(
                ActivityLogName::Admin,
                'role_created',
                "Created the role {$role->name}",
                subject: $role,
                changes: ['attributes' => $this->snapshot($role)],
                causer: $actor,
            );

            return $role;
        });

        return RoleResource::make($this->withCounts($role))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * One role, with its permissions.
     *
     * Requires `roles.view`.
     */
    public function show(Role $role): RoleResource
    {
        return new RoleResource($this->withCounts($role));
    }

    /**
     * Rename a role, change what it grants, or both.
     *
     * Requires `roles.update`. Permissions are replaced wholesale rather than
     * merged, because the role editor always submits the complete set it is
     * showing — a merge would make unticking a box impossible.
     */
    public function update(UpdateRoleRequest $request, Role $role): RoleResource
    {
        $this->guardAgainstReserved($role);

        $actor = $this->authenticatedUser($request);

        if ($request->has('permissions')) {
            /** @var list<string> $permissions */
            $permissions = $request->validated('permissions');

            $this->guardAgainstEscalation($actor, $permissions);
        }

        DB::transaction(function () use ($request, $role, $actor): void {
            $before = $this->snapshot($role);

            if ($request->has('name')) {
                $role->name = $request->string('name')->toString();
                $role->save();
            }

            if ($request->has('permissions')) {
                $role->syncPermissions($request->validated('permissions'));
            }

            $changes = $this->audit->diff($before, $this->snapshot($role));

            if ($changes['attributes'] === []) {
                return;
            }

            $this->audit->record(
                ActivityLogName::Admin,
                'role_updated',
                "Changed the role {$role->name}",
                subject: $role,
                changes: $changes,
                properties: $this->permissionDelta($changes),
                causer: $actor,
            );
        });

        return new RoleResource($this->withCounts($role->refresh()));
    }

    /**
     * Delete a role.
     *
     * Requires `roles.delete`. A role that staff still hold is refused rather
     * than cascaded: silently stripping someone of every permission is not a
     * side effect a delete should have.
     */
    public function destroy(Request $request, Role $role): JsonResponse
    {
        $this->guardAgainstReserved($role);

        $holders = $this->holderCount($role);

        if ($holders > 0) {
            throw new RoleInUseException($holders);
        }

        DB::transaction(function () use ($request, $role): void {
            $this->audit->record(
                ActivityLogName::Admin,
                'role_deleted',
                "Deleted the role {$role->name}",
                subject: $role,
                changes: ['old' => $this->snapshot($role)],
                causer: $this->authenticatedUser($request),
            );

            $role->syncPermissions([]);
            $role->delete();
        });

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @throws ReservedRoleException
     */
    protected function guardAgainstReserved(Role $role): void
    {
        if (RoleName::isReserved((string) $role->name)) {
            throw new ReservedRoleException((string) $role->name);
        }
    }

    /**
     * @param  list<string>  $permissions
     *
     * @throws PermissionEscalationException
     */
    protected function guardAgainstEscalation(User $actor, array $permissions): void
    {
        $excess = $actor->permissionsBeyondOwn($permissions);

        if ($excess !== []) {
            throw new PermissionEscalationException($excess);
        }
    }

    /**
     * How many staff hold one role.
     */
    protected function holderCount(Role $role): int
    {
        return $this->holderQuery()
            ->where(app(PermissionRegistrar::class)->pivotRole, $role->getKey())
            ->count();
    }

    /**
     * Holder counts for several roles at once, keyed by role id.
     *
     * @param  array<int, int|string>  $roleIds
     * @return array<int, int>
     */
    protected function holderCounts(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $pivot = app(PermissionRegistrar::class)->pivotRole;

        $rows = $this->holderQuery()
            ->whereIn($pivot, $roleIds)
            ->groupBy($pivot)
            ->select($pivot)
            ->selectRaw('COUNT(*) as aggregate')
            ->pluck('aggregate', $pivot);

        $counts = [];

        foreach ($rows as $roleId => $aggregate) {
            $counts[(int) $roleId] = (int) $aggregate;
        }

        return $counts;
    }

    /**
     * Staff holdings, counted straight off the pivot table.
     *
     * Spatie's `users` relation resolves its related model from the default
     * guard, and `auth:sanctum` has switched that default to the sanctum guard,
     * which has no user provider — so mid-request the relation resolves to null
     * and any query built on it dies. See {@see User::permissionGuard()}.
     */
    protected function holderQuery(): QueryBuilder
    {
        return DB::table((string) config('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass());
    }

    /**
     * What the activity log records about a role: its name and what it grants.
     * Reloaded each time, since an edit may have changed what it grants since
     * the relation was last read.
     *
     * @return array{name: string, permissions: list<string>}
     */
    protected function snapshot(Role $role): array
    {
        /** @var list<string> $permissions */
        $permissions = $role->load('permissions')->permissions->pluck('name')->sort()->values()->all();

        return ['name' => (string) $role->name, 'permissions' => $permissions];
    }

    /**
     * Which permissions an edit ticked and unticked. The full before-and-after
     * lists are in the changes; this saves a reader comparing thirty names by
     * eye to find the one that moved.
     *
     * @param  array{old: array<string, mixed>, attributes: array<string, mixed>}  $changes
     * @return array{permissions_added?: list<string>, permissions_removed?: list<string>}
     */
    protected function permissionDelta(array $changes): array
    {
        if (! array_key_exists('permissions', $changes['attributes'])) {
            return [];
        }

        /** @var list<string> $before */
        $before = $changes['old']['permissions'];
        /** @var list<string> $after */
        $after = $changes['attributes']['permissions'];

        return [
            'permissions_added' => array_values(array_diff($after, $before)),
            'permissions_removed' => array_values(array_diff($before, $after)),
        ];
    }

    protected function withCounts(Role $role): Role
    {
        $role->load('permissions');
        $role->setAttribute('users_count', $this->holderCount($role));

        return $role;
    }
}
