<?php

namespace Tests\Feature\Api;

use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

class ProfileTest extends ApiTestCase
{
    public function test_the_profile_endpoint_returns_the_effective_permission_set(): void
    {
        $role = $this->staffRole(
            'support',
            PermissionName::OrdersView,
            PermissionName::ReviewsModerate,
        );

        $user = User::factory()->withRole($role)->create();

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.me.show'))
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.roles', ['support'])
            ->assertJsonPath('data.is_staff', true)
            ->assertJsonFragment(['permissions' => [
                PermissionName::OrdersView->value,
                PermissionName::ReviewsModerate->value,
            ]]);
    }

    public function test_a_super_administrator_is_reported_as_holding_every_permission(): void
    {
        $user = User::factory()->withRole(RoleName::SuperAdmin)->create();

        $response = $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.me.show'))
            ->assertOk();

        $this->assertSame(PermissionName::values(), $response->json('data.permissions'));
    }

    public function test_the_profile_never_exposes_the_password_hash(): void
    {
        $user = User::factory()->customer()->create();

        $response = $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.me.show'))
            ->assertOk();

        $this->assertArrayNotHasKey('password', $response->json('data'));
        $this->assertArrayNotHasKey('remember_token', $response->json('data'));
    }

    public function test_the_profile_requires_authentication(): void
    {
        $this->getJson(route('api.v1.me.show'))->assertUnauthorized();
    }

    public function test_a_user_can_change_their_name(): void
    {
        $user = User::factory()->customer()->create(['name' => 'Ada']);

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.me.update'), ['name' => 'Ada Lovelace'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ada Lovelace');
    }

    public function test_changing_the_email_address_un_verifies_it_and_sends_a_new_link(): void
    {
        Notification::fake();

        $user = User::factory()->customer()->create(['email' => 'ada@example.com']);
        $this->assertTrue($user->hasVerifiedEmail());

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.me.update'), ['email' => 'ada.lovelace@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email', 'ada.lovelace@example.com')
            ->assertJsonPath('data.email_verified', false);

        $this->assertFalse($user->refresh()->hasVerifiedEmail());
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_resubmitting_the_same_address_does_not_un_verify_it(): void
    {
        Notification::fake();

        $user = User::factory()->customer()->create(['email' => 'ada@example.com']);

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.me.update'), ['email' => 'ada@example.com'])
            ->assertOk()
            ->assertJsonPath('data.email_verified', true);

        Notification::assertNothingSent();
    }

    public function test_an_address_already_taken_by_someone_else_is_rejected(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.me.update'), ['email' => 'taken@example.com'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_a_user_cannot_promote_themselves_by_posting_extra_fields(): void
    {
        $user = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.me.update'), [
                'name' => 'Ada',
                'is_active' => false,
                'roles' => [RoleName::SuperAdmin->value],
                'email_verified_at' => now()->toDateTimeString(),
            ])
            ->assertOk();

        $user->refresh();

        $this->assertTrue($user->is_active);
        $this->assertTrue($user->hasRole(RoleName::Customer->value));
        $this->assertFalse($user->hasRole(RoleName::SuperAdmin->value));
    }
}
