<?php

namespace Tests\Feature\Api;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * Staff accounts are created by an administrator who chooses the starting
 * password and passes it on. Nothing forces the holder to change it; the
 * profile endpoints are there if they want to.
 */
class StaffManagementTest extends ApiTestCase
{
    protected function superAdmin(): User
    {
        return User::factory()->withRole(RoleName::SuperAdmin)->create();
    }

    public function test_an_administrator_creates_a_staff_account_with_a_role(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Ada Lovelace',
                'email' => 'ada@example.com',
                'password' => self::VALID_PASSWORD,
                'role' => $role->name,
            ])
            ->assertCreated()
            ->assertJsonPath('data.email', 'ada@example.com')
            ->assertJsonPath('data.roles', ['Warehouse'])
            ->assertJsonPath('data.is_staff', true)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.permissions', [PermissionName::OrdersView->value])
            ->assertJsonMissingPath('data.password');

        $this->assertDatabaseHas('users', ['email' => 'ada@example.com']);
    }

    public function test_the_new_account_can_sign_in_with_the_password_the_administrator_set(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Ada Lovelace',
                'email' => 'ada@example.com',
                'password' => self::VALID_PASSWORD,
                'role' => $role->name,
            ])
            ->assertCreated();

        $this->asFreshRequest()
            ->postJson(route('api.v1.auth.login'), [
                'login' => 'ada@example.com',
                'password' => self::VALID_PASSWORD,
            ])
            ->assertOk()
            ->assertJsonPath('data.user.roles', ['Warehouse']);
    }

    public function test_the_holder_may_change_the_password_but_is_never_forced_to(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        $staff = User::factory()->withRole($role)->create(['password' => self::VALID_PASSWORD]);

        $token = $this->tokenFor($staff);

        // Nothing is blocked before a password change: the account works as is.
        $this->withToken($token)
            ->getJson(route('api.v1.me.show'))
            ->assertOk();

        $this->asFreshRequest()
            ->withToken($token)
            ->putJson(route('api.v1.auth.password.update'), [
                'current_password' => self::VALID_PASSWORD,
                'password' => 'An0ther-Passw0rd!',
                'password_confirmation' => 'An0ther-Passw0rd!',
            ])
            ->assertOk();
    }

    public function test_assigning_a_second_role_replaces_the_first(): void
    {
        $warehouse = $this->staffRole('Warehouse', PermissionName::OrdersView);
        $support = $this->staffRole('Support', PermissionName::ReviewsModerate);
        $staff = User::factory()->withRole($warehouse)->create();

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->putJson(route('api.v1.staff.update', $staff), ['role' => 'Support'])
            ->assertOk()
            ->assertJsonPath('data.roles', ['Support']);

        $this->assertSame(
            ['Support'],
            $staff->refresh()->roles->pluck('name')->all(),
            'A staff member holds exactly one role.',
        );
    }

    public function test_the_shopper_role_cannot_be_given_to_staff(): void
    {
        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Ada',
                'email' => 'ada@example.com',
                'password' => self::VALID_PASSWORD,
                'role' => RoleName::Customer->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');
    }

    public function test_a_role_that_does_not_exist_is_rejected(): void
    {
        $this->withToken($this->tokenFor($this->superAdmin()))
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Ada',
                'email' => 'ada@example.com',
                'password' => self::VALID_PASSWORD,
                'role' => 'Invented',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');
    }

    public function test_only_a_super_administrator_may_create_another_one(): void
    {
        $role = $this->staffRole(
            'Manager',
            PermissionName::StaffCreate,
            PermissionName::RolesAssign,
        );

        $this->withToken($this->tokenFor(User::factory()->withRole($role)->create()))
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Ada',
                'email' => 'ada@example.com',
                'password' => self::VALID_PASSWORD,
                'role' => RoleName::SuperAdmin->value,
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'ROLE_RESERVED');

        $this->assertDatabaseMissing('users', ['email' => 'ada@example.com']);
    }

    public function test_an_administrator_cannot_hand_out_permissions_they_do_not_hold(): void
    {
        $target = $this->staffRole('Powerful', PermissionName::StaffDelete);
        $role = $this->staffRole(
            'Manager',
            PermissionName::StaffCreate,
            PermissionName::RolesAssign,
            PermissionName::OrdersView,
        );

        $this->withToken($this->tokenFor(User::factory()->withRole($role)->create()))
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Ada',
                'email' => 'ada@example.com',
                'password' => self::VALID_PASSWORD,
                'role' => $target->name,
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'PERMISSION_ESCALATION');
    }

    public function test_changing_someones_role_requires_the_assign_permission(): void
    {
        $warehouse = $this->staffRole('Warehouse', PermissionName::OrdersView);
        $staff = User::factory()->withRole($warehouse)->create();

        $role = $this->staffRole(
            'Manager',
            PermissionName::StaffUpdate,
            PermissionName::OrdersView,
        );

        $actor = User::factory()->withRole($role)->create();
        $token = $this->tokenFor($actor);

        // The name is theirs to fix.
        $this->withToken($token)
            ->putJson(route('api.v1.staff.update', $staff), ['name' => 'Ada Lovelace'])
            ->assertOk();

        // What that colleague may do is not.
        $this->asFreshRequest()
            ->withToken($token)
            ->putJson(route('api.v1.staff.update', $staff), ['role' => 'Manager'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_the_listing_shows_staff_and_excludes_shoppers(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        User::factory()->count(2)->withRole($role)->create();
        User::factory()->count(3)->customer()->create();

        $admin = $this->superAdmin();

        $response = $this->withToken($this->tokenFor($admin))
            ->getJson(route('api.v1.staff.index'))
            ->assertOk();

        $emails = array_column($response->json('data'), 'email');

        $this->assertCount(3, $emails, 'Two staff plus the administrator making the request.');
        $this->assertContains($admin->email, $emails);
    }

    public function test_a_shopper_is_not_reachable_through_the_staff_endpoints(): void
    {
        $shopper = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->getJson(route('api.v1.staff.show', $shopper))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_an_administrator_cannot_delete_their_own_account(): void
    {
        $admin = $this->superAdmin();

        $this->withToken($this->tokenFor($admin))
            ->deleteJson(route('api.v1.staff.destroy', $admin))
            ->assertForbidden()
            ->assertJsonPath('code', 'SELF_MODIFICATION');

        $this->assertNotNull(User::query()->find($admin->getKey()));
    }

    public function test_an_administrator_cannot_deactivate_their_own_account(): void
    {
        $admin = $this->superAdmin();

        $this->withToken($this->tokenFor($admin))
            ->putJson(route('api.v1.staff.update', $admin), ['is_active' => false])
            ->assertForbidden()
            ->assertJsonPath('code', 'SELF_MODIFICATION');

        $this->assertTrue($admin->refresh()->is_active);
    }

    public function test_a_super_administrator_is_untouchable_by_ordinary_staff(): void
    {
        $target = $this->superAdmin();

        $role = $this->staffRole(
            'Manager',
            PermissionName::StaffUpdate,
            PermissionName::StaffDelete,
        );

        $this->withToken($this->tokenFor(User::factory()->withRole($role)->create()))
            ->deleteJson(route('api.v1.staff.destroy', $target))
            ->assertForbidden()
            ->assertJsonPath('code', 'ROLE_RESERVED');

        $this->assertNotNull(User::query()->find($target->getKey()));
    }

    public function test_deactivating_a_staff_member_stops_their_existing_token(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        $staff = User::factory()->withRole($role)->create();
        $staffToken = $this->tokenFor($staff);

        $this->withToken($staffToken)->getJson(route('api.v1.me.show'))->assertOk();

        $this->asFreshRequest()
            ->withToken($this->tokenFor($this->superAdmin()))
            ->putJson(route('api.v1.staff.update', $staff), ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->asFreshRequest()
            ->withToken($staffToken)
            ->getJson(route('api.v1.me.show'))
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    public function test_deleting_a_staff_member_revokes_their_tokens(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        $staff = User::factory()->withRole($role)->create();
        $staffToken = $this->tokenFor($staff);

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->deleteJson(route('api.v1.staff.destroy', $staff))
            ->assertNoContent();

        $this->assertNull(User::query()->find($staff->getKey()));
        $this->assertSoftDeleted($staff);
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->asFreshRequest()
            ->withToken($staffToken)
            ->getJson(route('api.v1.me.show'))
            ->assertUnauthorized();
    }

    public function test_an_administrator_may_reset_someones_password(): void
    {
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        $staff = User::factory()->withRole($role)->create();

        $this->withToken($this->tokenFor($this->superAdmin()))
            ->putJson(route('api.v1.staff.update', $staff), ['password' => 'Rese7-Passw0rd!'])
            ->assertOk();

        $this->asFreshRequest()
            ->postJson(route('api.v1.auth.login'), [
                'login' => $staff->email,
                'password' => 'Rese7-Passw0rd!',
            ])
            ->assertOk();
    }

    public function test_creating_staff_requires_the_create_permission(): void
    {
        $role = $this->staffRole('Viewer', PermissionName::StaffView);

        $this->withToken($this->tokenFor(User::factory()->withRole($role)->create()))
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Ada',
                'email' => 'ada@example.com',
                'password' => self::VALID_PASSWORD,
                'role' => 'Viewer',
            ])
            ->assertForbidden();
    }

    public function test_the_staff_endpoints_require_authentication(): void
    {
        $this->getJson(route('api.v1.staff.index'))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }
}
