<?php

namespace Database\Seeders;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Projects the permission catalogue into the database, and creates the two
 * roles the application reserves for itself.
 *
 * This seeder is idempotent and safe to re-run on every deploy: it is how new
 * permissions reach an existing environment.
 *
 * It deliberately does not touch any other role. Staff roles are created by the
 * store owner in the back office, so they are data, not configuration — a
 * deploy that re-synced them would silently undo whatever the owner had set up.
 * That is also why permissions are only ever added here and never pruned: a
 * permission still granted to a custom role must not vanish from underneath it.
 */
class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $guard = User::permissionGuard();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::transaction(function () use ($guard): void {
            foreach (PermissionName::cases() as $permission) {
                Permission::findOrCreate($permission->value, $guard);
            }

            foreach (RoleName::cases() as $roleName) {
                $role = Role::findOrCreate($roleName->value, $guard);

                $role->syncPermissions(array_map(
                    static fn (PermissionName $permission): string => $permission->value,
                    $roleName->permissions(),
                ));
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
