<?php

namespace Tests\Feature\Api;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Role;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * The store owner builds his own roles: nothing but the two reserved names is
 * shipped in code, so these endpoints are the only way staff roles come to
 * exist.
 */
class RoleManagementTest extends ApiTestCase
{
    protected function superAdmin(): User
    {
        return User::factory()->withRole(RoleName::SuperAdmin)->create();
    }

    public function test_a_super_administrator_creates_a_role_with_permissions(): void
    {
        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson(route('api.v1.roles.store'), [
                'name' => 'Warehouse',
                'permissions' => [
                    PermissionName::OrdersView->value,
                    PermissionName::InventoryAdjust->value,
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Warehouse')
            ->assertJsonPath('data.is_reserved', false)
            ->assertJsonPath('data.users_count', 0)
            ->assertJsonPath('data.permissions', [
                PermissionName::OrdersView->value,
                PermissionName::InventoryAdjust->value,
            ]);

        $role = Role::findByName('Warehouse', User::permissionGuard());

        $this->assertEqualsCanonicalizing(
            [PermissionName::OrdersView->value, PermissionName::InventoryAdjust->value],
            $role->permissions->pluck('name')->all(),
        );
    }

    public function test_a_role_may_be_created_with_nothing_ticked_yet(): void
    {
        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson(route('api.v1.roles.store'), ['name' => 'Draft', 'permissions' => []])
            ->assertCreated()
            ->assertJsonPath('data.permissions', []);
    }

    public function test_the_reserved_names_cannot_be_taken(): void
    {
        $token = $this->tokenFor($this->superAdmin());

        foreach (RoleName::values() as $reserved) {
            $this->withToken($token)
                ->postJson(route('api.v1.roles.store'), ['name' => $reserved, 'permissions' => []])
                ->assertStatus(422)
                ->assertJsonPath('code', 'VALIDATION_FAILED')
                ->assertJsonValidationErrors('name');
        }
    }

    public function test_a_duplicate_role_name_is_rejected(): void
    {
        $this->staffRole('Warehouse');

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson(route('api.v1.roles.store'), ['name' => 'Warehouse', 'permissions' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_a_permission_the_application_does_not_define_is_rejected(): void
    {
        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson(route('api.v1.roles.store'), [
                'name' => 'Invented',
                'permissions' => ['orders.teleport'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('permissions.0');
    }

    public function test_updating_a_role_replaces_its_permissions_rather_than_merging_them(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView, PermissionName::InventoryAdjust);

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->putJson(route('api.v1.roles.update', $role), [
                'name' => 'Fulfilment',
                'permissions' => [PermissionName::OrdersFulfil->value],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Fulfilment')
            ->assertJsonPath('data.permissions', [PermissionName::OrdersFulfil->value]);

        $this->assertSame(
            [PermissionName::OrdersFulfil->value],
            $role->refresh()->permissions->pluck('name')->all(),
            'Unticking a box must actually revoke the permission.',
        );
    }

    public function test_a_reserved_role_cannot_be_edited(): void
    {
        $role = Role::findByName(RoleName::SuperAdmin->value, User::permissionGuard());

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->putJson(route('api.v1.roles.update', $role), ['name' => 'Owner'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ROLE_RESERVED');

        $this->assertSame(RoleName::SuperAdmin->value, $role->refresh()->name);
    }

    public function test_a_reserved_role_cannot_be_deleted(): void
    {
        $role = Role::findByName(RoleName::Customer->value, User::permissionGuard());

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->deleteJson(route('api.v1.roles.destroy', $role))
            ->assertForbidden()
            ->assertJsonPath('code', 'ROLE_RESERVED');

        $this->assertNotNull(Role::query()->find($role->getKey()));
    }

    public function test_an_unused_role_is_deleted(): void
    {
        $role = $this->staffRole('Temporary', PermissionName::ReportsView);

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->deleteJson(route('api.v1.roles.destroy', $role))
            ->assertNoContent();

        $this->assertNull(Role::query()->find($role->getKey()));
        $this->assertSoftDeleted($role);
    }

    public function test_a_role_staff_still_hold_cannot_be_deleted(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        User::factory()->withRole($role)->create();

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->deleteJson(route('api.v1.roles.destroy', $role))
            ->assertStatus(409)
            ->assertJsonPath('code', 'ROLE_IN_USE');

        $this->assertNotNull(Role::query()->find($role->getKey()));
    }

    public function test_the_index_reports_how_many_staff_hold_each_role(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        User::factory()->count(2)->withRole($role)->create();

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->getJson(route('api.v1.roles.index'))
            ->assertOk()
            ->assertJsonFragment([
                'name' => 'Warehouse',
                'is_reserved' => false,
                'users_count' => 2,
            ])
            ->assertJsonFragment([
                'name' => RoleName::SuperAdmin->value,
                'is_reserved' => true,
            ]);
    }

    public function test_a_role_editor_cannot_grant_permissions_they_do_not_hold(): void
    {
        $role = $this->staffRole(
            'Supervisor',
            PermissionName::RolesView,
            PermissionName::RolesCreate,
            PermissionName::OrdersView,
        );

        $this->withToken($this->tokenFor(User::factory()->withRole($role)->create()))
            ->postJson(route('api.v1.roles.store'), [
                'name' => 'Escalated',
                'permissions' => [PermissionName::OrdersView->value, PermissionName::StaffDelete->value],
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'PERMISSION_ESCALATION');

        $this->assertNull(Role::query()->where('name', 'Escalated')->first());
    }

    public function test_a_role_editor_may_grant_permissions_they_do_hold(): void
    {
        $role = $this->staffRole(
            'Supervisor',
            PermissionName::RolesCreate,
            PermissionName::OrdersView,
        );

        $this->withToken($this->tokenFor(User::factory()->withRole($role)->create()))
            ->postJson(route('api.v1.roles.store'), [
                'name' => 'Junior',
                'permissions' => [PermissionName::OrdersView->value],
            ])
            ->assertCreated();
    }

    public function test_creating_a_role_requires_the_create_permission(): void
    {
        $role = $this->staffRole('Viewer', PermissionName::RolesView);

        $this->withToken($this->tokenFor(User::factory()->withRole($role)->create()))
            ->postJson(route('api.v1.roles.store'), ['name' => 'Nope', 'permissions' => []])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_deleting_a_role_requires_the_delete_permission(): void
    {
        $target = $this->staffRole('Temporary');
        $role = $this->staffRole('Viewer', PermissionName::RolesView, PermissionName::RolesUpdate);

        $this->withToken($this->tokenFor(User::factory()->withRole($role)->create()))
            ->deleteJson(route('api.v1.roles.destroy', $target))
            ->assertForbidden();

        $this->assertNotNull(Role::query()->find($target->getKey()));
    }
}
