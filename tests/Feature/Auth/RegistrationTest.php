<?php

namespace Tests\Feature\Auth;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

class RegistrationTest extends ApiTestCase
{
    public function test_a_shopper_can_register_and_receives_a_token(): void
    {
        Notification::fake();

        $response = $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
            'device_name' => 'web',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.token.token_type', 'Bearer')
            ->assertJsonPath('data.user.email', 'ada@example.com')
            ->assertJsonPath('data.user.email_verified', false)
            ->assertJsonPath('data.user.roles', [RoleName::Customer->value])
            ->assertJsonStructure(['data' => ['token' => ['token', 'token_type', 'expires_at', 'abilities']]]);

        $user = User::query()->where('email', 'ada@example.com')->sole();

        $this->assertTrue($user->hasRole(RoleName::Customer->value));
        $this->assertCount(1, $user->tokens);
        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_a_new_registration_carries_no_staff_permissions(): void
    {
        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])->assertCreated()->assertJsonPath('data.user.permissions', []);
    }

    public function test_the_email_address_is_normalised_to_lower_case(): void
    {
        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada Lovelace',
            'email' => '  Ada@Example.COM ',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'ada@example.com']);
    }

    public function test_a_duplicate_address_is_rejected_regardless_of_case(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada Lovelace',
            'email' => 'ADA@example.com',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('email');
    }

    public function test_a_password_that_fails_the_policy_is_rejected(): void
    {
        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_is_rate_limited(): void
    {
        $limit = (int) config('security.rate_limits.register');

        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->postJson(route('api.v1.auth.register'), [
                'name' => 'Ada Lovelace',
                'email' => "ada{$attempt}@example.com",
                'password' => self::VALID_PASSWORD,
                'password_confirmation' => self::VALID_PASSWORD,
            ])->assertCreated();
        }

        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada Lovelace',
            'email' => 'one-too-many@example.com',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }
}
