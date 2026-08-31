<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Tests\ApiTestCase;

class LoginTest extends ApiTestCase
{
    public function test_valid_credentials_return_a_bearer_token(): void
    {
        $user = User::factory()->customer()->create([
            'email' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
        ]);

        $response = $this->postJson(route('api.v1.auth.login'), [
            'email' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
            'device_name' => 'iPhone',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.token.token_type', 'Bearer');

        $this->assertNotNull($user->refresh()->last_login_at);
        $this->assertSame('iPhone', $user->tokens()->sole()->name);
    }

    public function test_an_issued_token_authenticates_subsequent_requests(): void
    {
        $user = User::factory()->customer()->create(['password' => self::VALID_PASSWORD]);

        $token = $this->postJson(route('api.v1.auth.login'), [
            'email' => $user->email,
            'password' => self::VALID_PASSWORD,
        ])->json('data.token.token');

        $this->withToken($token)
            ->getJson(route('api.v1.me.show'))
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }

    public function test_a_wrong_password_and_an_unknown_address_are_indistinguishable(): void
    {
        User::factory()->create(['email' => 'ada@example.com', 'password' => self::VALID_PASSWORD]);

        $wrongPassword = $this->postJson(route('api.v1.auth.login'), [
            'email' => 'ada@example.com',
            'password' => 'not-the-password',
        ])->assertStatus(422);

        $unknownAddress = $this->postJson(route('api.v1.auth.login'), [
            'email' => 'nobody@example.com',
            'password' => 'not-the-password',
        ])->assertStatus(422);

        $this->assertSame(
            $wrongPassword->json('errors.email'),
            $unknownAddress->json('errors.email'),
            'The two failures must be indistinguishable, or the endpoint enumerates accounts.',
        );
    }

    public function test_a_deactivated_account_cannot_sign_in(): void
    {
        User::factory()->inactive()->create([
            'email' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
        ]);

        $this->postJson(route('api.v1.auth.login'), [
            'email' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    public function test_a_token_stops_working_once_the_account_is_deactivated(): void
    {
        $user = User::factory()->customer()->create();
        $token = $this->tokenFor($user);

        $this->withToken($token)->getJson(route('api.v1.me.show'))->assertOk();

        $user->forceFill(['is_active' => false])->save();

        $this->asFreshRequest()
            ->withToken($token)
            ->getJson(route('api.v1.me.show'))
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        User::factory()->create(['email' => 'ada@example.com', 'password' => self::VALID_PASSWORD]);

        $limit = (int) config('security.rate_limits.login');

        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->postJson(route('api.v1.auth.login'), [
                'email' => 'ada@example.com',
                'password' => 'wrong',
            ])->assertStatus(422);
        }

        $this->postJson(route('api.v1.auth.login'), [
            'email' => 'ada@example.com',
            'password' => 'wrong',
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');
    }
}
