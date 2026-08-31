<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Tests\ApiTestCase;

class AccessTokenTest extends ApiTestCase
{
    public function test_a_user_can_list_their_own_tokens(): void
    {
        $user = User::factory()->customer()->create();
        $current = $this->tokenFor($user, 'laptop');
        $this->tokenFor($user, 'phone');

        User::factory()->customer()->create()->issueAccessToken('someone-elses');

        $response = $this->withToken($current)
            ->getJson(route('api.v1.auth.tokens.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $names = array_column($response->json('data'), 'name');
        sort($names);

        $this->assertSame(['laptop', 'phone'], $names);
        $this->assertNotContains('someone-elses', $names);
    }

    public function test_the_token_in_use_is_flagged(): void
    {
        $user = User::factory()->customer()->create();
        $current = $this->tokenFor($user, 'laptop');
        $this->tokenFor($user, 'phone');

        $response = $this->withToken($current)
            ->getJson(route('api.v1.auth.tokens.index'))
            ->assertOk();

        $flagged = array_values(array_filter(
            $response->json('data'),
            static fn (array $token): bool => $token['is_current'] === true,
        ));

        $this->assertCount(1, $flagged);
        $this->assertSame('laptop', $flagged[0]['name']);
    }

    public function test_the_token_value_is_never_listed(): void
    {
        $user = User::factory()->customer()->create();

        $response = $this->withToken($this->tokenFor($user, 'laptop'))
            ->getJson(route('api.v1.auth.tokens.index'))
            ->assertOk();

        $this->assertArrayNotHasKey('token', $response->json('data.0'));
    }

    public function test_a_user_can_revoke_one_of_their_own_tokens(): void
    {
        $user = User::factory()->customer()->create();
        $current = $this->tokenFor($user, 'laptop');
        $phone = $this->tokenFor($user, 'phone');
        $phoneId = $user->tokens()->where('name', 'phone')->sole()->id;

        $this->withToken($current)
            ->deleteJson(route('api.v1.auth.tokens.destroy', ['token' => $phoneId]))
            ->assertNoContent();

        $this->asFreshRequest()->withToken($phone)->getJson(route('api.v1.me.show'))->assertUnauthorized();
        $this->asFreshRequest()->withToken($current)->getJson(route('api.v1.me.show'))->assertOk();
    }

    public function test_a_user_cannot_revoke_somebody_elses_token(): void
    {
        $user = User::factory()->customer()->create();
        $victim = User::factory()->customer()->create();
        $victimToken = $victim->issueAccessToken('victim-laptop');

        $this->withToken($this->tokenFor($user))
            ->deleteJson(route('api.v1.auth.tokens.destroy', ['token' => $victimToken->accessToken->getKey()]))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        $this->assertSame(1, $victim->tokens()->count());
    }
}
