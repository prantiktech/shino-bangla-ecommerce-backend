<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Drops the staff roles that used to ship in code.
 *
 * The store owner now builds roles in the back office, so shipping "admin",
 * "catalog-manager", "order-manager" and "support" would put rows in the role
 * list that he never created and cannot meaningfully be told the origin of.
 *
 * A preset that already has staff assigned to it is left alone: taking access
 * away from a working account is not something a deploy should do quietly. It
 * simply becomes an ordinary editable role, which is harmless.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    protected array $presets = [
        'admin',
        'catalog-manager',
        'order-manager',
        'support',
    ];

    /**
     * Written against the tables rather than the Role model: a migration must
     * keep working as the models change, and later ones made roles and users
     * soft deleting, which this migration predates.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $roles = (string) config('permission.table_names.roles');
        $modelHasRoles = (string) config('permission.table_names.model_has_roles');
        $roleHasPermissions = (string) config('permission.table_names.role_has_permissions');
        $pivotRole = app(PermissionRegistrar::class)->pivotRole;

        $unheld = DB::table($roles)
            ->whereIn('name', $this->presets)
            ->whereNotExists(static function ($query) use ($modelHasRoles, $roles, $pivotRole): void {
                $query->selectRaw('1')
                    ->from($modelHasRoles)
                    ->whereColumn("{$modelHasRoles}.{$pivotRole}", "{$roles}.id");
            })
            ->pluck('id');

        DB::table($roleHasPermissions)->whereIn($pivotRole, $unheld)->delete();
        DB::table($roles)->whereIn('id', $unheld)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Irreversible on purpose: the permission sets these roles carried lived in
     * an enum that no longer exists, so recreating them would invent data.
     */
    public function down(): void
    {
        //
    }
};
