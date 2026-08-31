<?php

namespace Tests\Feature;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\ApiTestCase;

class RolePermissionSeederTest extends ApiTestCase
{
    public function test_every_permission_and_role_in_the_enums_exists(): void
    {
        $this->assertEqualsCanonicalizing(
            PermissionName::values(),
            Permission::query()->pluck('name')->all(),
        );

        $this->assertEqualsCanonicalizing(
            RoleName::values(),
            Role::query()->pluck('name')->all(),
        );
    }

    public function test_each_role_holds_exactly_the_permissions_it_declares(): void
    {
        foreach (RoleName::cases() as $roleName) {
            $expected = array_map(
                static fn (PermissionName $permission): string => $permission->value,
                $roleName->permissions(),
            );

            $actual = Role::findByName($roleName->value)
                ->permissions
                ->pluck('name')
                ->all();

            $this->assertEqualsCanonicalizing(
                $expected,
                $actual,
                "Role {$roleName->value} does not hold the permissions it declares.",
            );
        }
    }

    public function test_re_running_the_seeder_changes_nothing(): void
    {
        $permissionsBefore = Permission::query()->count();
        $rolesBefore = Role::query()->count();

        $this->seed(RolePermissionSeeder::class);

        $this->assertSame($permissionsBefore, Permission::query()->count());
        $this->assertSame($rolesBefore, Role::query()->count());
    }

    public function test_re_running_the_seeder_keeps_directly_granted_permissions(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(PermissionName::ReportsView->value);

        $this->seed(RolePermissionSeeder::class);

        $this->assertTrue($user->refresh()->hasDirectPermission(PermissionName::ReportsView->value));
    }

    public function test_re_running_the_seeder_leaves_custom_roles_untouched(): void
    {
        $role = $this->staffRole('warehouse', PermissionName::OrdersView, PermissionName::InventoryAdjust);

        $this->seed(RolePermissionSeeder::class);

        $this->assertNotNull(Role::query()->where('name', 'warehouse')->first());
        $this->assertEqualsCanonicalizing(
            [PermissionName::OrdersView->value, PermissionName::InventoryAdjust->value],
            $role->refresh()->permissions->pluck('name')->all(),
            'A deploy must not undo the roles the store owner built in the back office.',
        );
    }

    public function test_the_seeder_ships_only_the_two_reserved_roles(): void
    {
        $this->assertEqualsCanonicalizing(
            ['super-admin', 'customer'],
            Role::query()->pluck('name')->all(),
            'Staff roles are created by the store owner, not shipped in code.',
        );
    }

    public function test_the_customer_role_grants_nothing(): void
    {
        $this->assertSame([], RoleName::Customer->permissions());
        $this->assertCount(0, Role::findByName(RoleName::Customer->value)->permissions);
    }
}
