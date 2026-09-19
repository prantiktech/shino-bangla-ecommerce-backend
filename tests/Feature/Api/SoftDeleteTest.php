<?php

namespace Tests\Feature\Api;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

/**
 * Deleting through the API marks a record deleted instead of erasing it. The
 * record must then behave as if it were gone - except that it no longer holds
 * on to its email address, phone number or name.
 */
class SoftDeleteTest extends ApiTestCase
{
    protected function superAdmin(): User
    {
        return User::factory()->withRole(RoleName::SuperAdmin)->create();
    }

    public function test_a_deleted_staff_member_is_kept_but_hidden_everywhere(): void
    {
        $admin = $this->superAdmin();
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        $staff = User::factory()->withRole($role)->create(['email' => 'karim@shop.com', 'password' => self::VALID_PASSWORD]);
        $token = $this->tokenFor($admin);

        $this->withToken($token)->deleteJson(route('api.v1.staff.destroy', $staff))->assertNoContent();

        $this->assertSoftDeleted($staff);

        $this->withToken($token)->getJson(route('api.v1.staff.show', $staff))->assertNotFound();
        $this->withToken($token)->deleteJson(route('api.v1.staff.destroy', $staff))->assertNotFound();
        $this->assertNotContains(
            $staff->id,
            $this->withToken($token)->getJson(route('api.v1.staff.index'))->json('data.*.id'),
        );

        $this->asFreshRequest()
            ->withoutToken()
            ->postJson(route('api.v1.auth.login'), ['login' => 'karim@shop.com', 'password' => self::VALID_PASSWORD])
            ->assertStatus(422);
    }

    public function test_a_deleted_staff_members_email_can_be_given_to_a_new_account(): void
    {
        $admin = $this->superAdmin();
        $role = $this->staffRole('Warehouse', PermissionName::OrdersView);
        $old = User::factory()->withRole($role)->create(['email' => 'karim@shop.com']);
        $token = $this->tokenFor($admin);

        $this->withToken($token)->deleteJson(route('api.v1.staff.destroy', $old))->assertNoContent();

        $newId = $this->withToken($token)
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Karim Again',
                'email' => 'karim@shop.com',
                'password' => self::VALID_PASSWORD,
                'role' => 'Warehouse',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->assertNotSame($old->id, $newId);
        $this->assertSoftDeleted($old);
    }

    public function test_a_deleted_customers_email_and_number_can_register_again(): void
    {
        Notification::fake();

        $old = User::factory()->customer()->create(['email' => 'ada@example.com', 'phone' => '+8801712345678']);
        $old->delete();

        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada',
            'login' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])->assertAccepted();

        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada',
            'login' => '01712345678',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])->assertAccepted();

        $this->assertSame(2, User::query()->count());
        $this->assertSame(3, User::withTrashed()->count());
    }

    public function test_two_live_accounts_still_cannot_share_an_email(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->expectException(UniqueConstraintViolationException::class);

        User::factory()->create(['email' => 'ada@example.com']);
    }

    public function test_a_deleted_role_is_hidden_and_its_name_can_be_reused(): void
    {
        $admin = $this->superAdmin();
        $token = $this->tokenFor($admin);
        $role = $this->staffRole('Temporary', PermissionName::ReportsView);

        $this->withToken($token)->deleteJson(route('api.v1.roles.destroy', $role))->assertNoContent();

        $this->assertSoftDeleted($role);
        $this->withToken($token)->getJson(route('api.v1.roles.show', $role))->assertNotFound();
        $this->assertNotContains('Temporary', $this->withToken($token)->getJson(route('api.v1.roles.index'))->json('data.*.name'));

        $this->withToken($token)
            ->postJson(route('api.v1.roles.store'), ['name' => 'Temporary', 'permissions' => []])
            ->assertCreated();

        $this->assertSame(1, Role::query()->where('name', 'Temporary')->count());
        $this->assertSame(2, Role::withTrashed()->where('name', 'Temporary')->count());
    }

    public function test_a_deleted_role_cannot_be_given_to_staff(): void
    {
        $admin = $this->superAdmin();
        $token = $this->tokenFor($admin);
        $role = $this->staffRole('Temporary', PermissionName::ReportsView);

        $this->withToken($token)->deleteJson(route('api.v1.roles.destroy', $role))->assertNoContent();

        $this->withToken($token)
            ->postJson(route('api.v1.staff.store'), [
                'name' => 'Ada',
                'email' => 'ada@shop.com',
                'password' => self::VALID_PASSWORD,
                'role' => 'Temporary',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);
    }
}
