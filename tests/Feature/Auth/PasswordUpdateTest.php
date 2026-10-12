<?php

namespace Tests\Feature\Auth;

use App\Enums\PermissionName;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\ApiTestCase;

class PasswordUpdateTest extends ApiTestCase
{
    public function test_a_user_can_change_their_password(): void
    {
        $user = User::factory()->customer()->create(['password' => self::VALID_PASSWORD]);

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.auth.password.update'), [
                'current_password' => self::VALID_PASSWORD,
                'password' => 'An0ther-Passw0rd!',
                'password_confirmation' => 'An0ther-Passw0rd!',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('An0ther-Passw0rd!', $user->refresh()->password ?? ''));
    }

    public function test_changing_the_password_signs_other_devices_out_but_not_this_one(): void
    {
        $user = User::factory()->customer()->create(['password' => self::VALID_PASSWORD]);
        $current = $this->tokenFor($user, 'this-device');
        $other = $this->tokenFor($user, 'other-device');

        $this->withToken($current)
            ->putJson(route('api.v1.auth.password.update'), [
                'current_password' => self::VALID_PASSWORD,
                'password' => 'An0ther-Passw0rd!',
                'password_confirmation' => 'An0ther-Passw0rd!',
            ])
            ->assertOk();

        $this->assertSame(1, $user->tokens()->count());
        $this->asFreshRequest()->withToken($current)->getJson(route('api.v1.me.show'))->assertOk();
        $this->asFreshRequest()->withToken($other)->getJson(route('api.v1.me.show'))->assertUnauthorized();
    }

    public function test_the_current_password_must_be_correct(): void
    {
        $user = User::factory()->customer()->create(['password' => self::VALID_PASSWORD]);

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.auth.password.update'), [
                'current_password' => 'not-the-current-one',
                'password' => 'An0ther-Passw0rd!',
                'password_confirmation' => 'An0ther-Passw0rd!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        $this->assertTrue(Hash::check(self::VALID_PASSWORD, $user->refresh()->password ?? ''));
    }

    public function test_the_new_password_must_differ_from_the_current_one(): void
    {
        $user = User::factory()->customer()->create(['password' => self::VALID_PASSWORD]);

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.auth.password.update'), [
                'current_password' => self::VALID_PASSWORD,
                'password' => self::VALID_PASSWORD,
                'password_confirmation' => self::VALID_PASSWORD,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_a_google_account_sets_its_first_password_without_a_current_one(): void
    {
        $user = User::factory()->customer()->viaGoogle()->create();

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.auth.password.update'), [
                'password' => 'N3w-Passw0rd-123!',
                'password_confirmation' => 'N3w-Passw0rd-123!',
            ])
            ->assertOk();

        $this->assertTrue(Hash::check('N3w-Passw0rd-123!', $user->refresh()->password ?? ''));
    }

    public function test_an_account_with_a_password_must_still_confirm_it(): void
    {
        $user = User::factory()->customer()->create(['password' => self::VALID_PASSWORD]);

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.auth.password.update'), [
                'password' => 'N3w-Passw0rd-123!',
                'password_confirmation' => 'N3w-Passw0rd-123!',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['current_password']);
    }

    public function test_a_customer_may_change_to_a_short_simple_password_but_staff_may_not(): void
    {
        $customer = User::factory()->customer()->create(['password' => self::VALID_PASSWORD]);

        $this->withToken($this->tokenFor($customer))
            ->putJson(route('api.v1.auth.password.update'), [
                'current_password' => self::VALID_PASSWORD,
                'password' => 'abcd',
                'password_confirmation' => 'abcd',
            ])
            ->assertOk();

        $staff = User::factory()->create(['password' => self::VALID_PASSWORD]);
        $staff->assignRole($this->staffRole('packer', PermissionName::OrdersView));

        $this->asFreshRequest()->withToken($this->tokenFor($staff))
            ->putJson(route('api.v1.auth.password.update'), [
                'current_password' => self::VALID_PASSWORD,
                'password' => 'abcd',
                'password_confirmation' => 'abcd',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);
    }
}
