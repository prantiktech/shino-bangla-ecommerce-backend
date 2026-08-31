<?php

namespace Tests\Feature\Api;

use App\Enums\PermissionName;
use App\Enums\PermissionPage;
use App\Enums\RoleName;
use App\Models\User;
use Spatie\Permission\Models\Role;
use Tests\ApiTestCase;

class AuthorizationTest extends ApiTestCase
{
    public function test_a_customer_cannot_reach_the_back_office(): void
    {
        $user = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.roles.index'))
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_a_staff_member_without_the_permission_is_refused(): void
    {
        $role = $this->staffRole('warehouse', PermissionName::OrdersView);
        $user = User::factory()->withRole($role)->create();

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.roles.index'))
            ->assertForbidden();
    }

    public function test_a_staff_member_holding_the_permission_is_allowed(): void
    {
        $role = $this->staffRole('role-editor', PermissionName::RolesView);
        $user = User::factory()->withRole($role)->create();

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.roles.index'))
            ->assertOk()
            ->assertJsonCount(Role::query()->count(), 'data');
    }

    public function test_a_permission_granted_directly_is_enough(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(PermissionName::RolesView->value);

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.roles.index'))
            ->assertOk();
    }

    public function test_a_super_administrator_bypasses_every_permission_check(): void
    {
        $user = User::factory()->withRole(RoleName::SuperAdmin)->create();

        $this->assertSame([], RoleName::SuperAdmin->permissions());
        $this->assertSame(0, $user->permissions()->count());

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.roles.index'))
            ->assertOk();
    }

    public function test_revoking_a_permission_takes_effect_without_a_new_token(): void
    {
        $role = $this->staffRole('role-editor', PermissionName::RolesView);
        $user = User::factory()->withRole($role)->create();
        $token = $this->tokenFor($user);

        $this->withToken($token)->getJson(route('api.v1.roles.index'))->assertOk();

        $user->removeRole($role);

        $this->asFreshRequest()
            ->withToken($token)
            ->getJson(route('api.v1.roles.index'))
            ->assertForbidden();
    }

    public function test_re_cutting_a_role_takes_effect_without_a_new_token(): void
    {
        $role = $this->staffRole('role-editor', PermissionName::RolesView);
        $user = User::factory()->withRole($role)->create();
        $token = $this->tokenFor($user);

        $this->withToken($token)->getJson(route('api.v1.roles.index'))->assertOk();

        $role->syncPermissions([PermissionName::OrdersView->value]);

        $this->asFreshRequest()
            ->withToken($token)
            ->getJson(route('api.v1.roles.index'))
            ->assertForbidden();
    }

    public function test_the_permission_catalogue_is_grouped_into_back_office_pages(): void
    {
        $role = $this->staffRole('role-editor', PermissionName::RolesView);
        $user = User::factory()->withRole($role)->create();

        $ordersIndex = array_search(PermissionPage::Orders, PermissionPage::cases(), true);

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.permissions.index'))
            ->assertOk()
            ->assertJsonCount(count(PermissionPage::cases()), 'data')
            ->assertJsonPath('data.*.page', array_map(
                static fn (PermissionPage $page): string => $page->value,
                PermissionPage::cases(),
            ))
            // Flattening the pages back out must reproduce the catalogue exactly:
            // every permission on exactly one page, and none invented.
            ->assertJsonPath('data.*.permissions.*.name', PermissionName::values())
            ->assertJsonPath("data.{$ordersIndex}.label", 'Orders')
            ->assertJsonPath("data.{$ordersIndex}.permissions.4", [
                'name' => PermissionName::OrdersRefund->value,
                'action' => 'refund',
                'label' => 'Refund',
            ]);
    }

    public function test_back_office_routes_require_authentication(): void
    {
        $this->getJson(route('api.v1.roles.index'))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }
}
