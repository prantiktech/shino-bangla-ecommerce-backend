<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Tests\ApiTestCase;

class LogoutTest extends ApiTestCase
{
    public function test_signing_out_revokes_only_the_token_that_was_used(): void
    {
        $user = User::factory()->customer()->create();
        $phone = $this->tokenFor($user, 'phone');
        $laptop = $this->tokenFor($user, 'laptop');

        $this->withToken($phone)
            ->postJson(route('api.v1.auth.logout'))
            ->assertNoContent();

        $this->assertSame(1, $user->tokens()->count());

        $this->asFreshRequest()->withToken($phone)->getJson(route('api.v1.me.show'))->assertUnauthorized();
        $this->asFreshRequest()->withToken($laptop)->getJson(route('api.v1.me.show'))->assertOk();
    }

    public function test_signing_out_everywhere_revokes_every_token(): void
    {
        $user = User::factory()->customer()->create();
        $phone = $this->tokenFor($user, 'phone');
        $laptop = $this->tokenFor($user, 'laptop');

        $this->withToken($phone)
            ->postJson(route('api.v1.auth.logout.all'))
            ->assertNoContent();

        $this->assertSame(0, $user->tokens()->count());
        $this->asFreshRequest()->withToken($laptop)->getJson(route('api.v1.me.show'))->assertUnauthorized();
    }

    public function test_signing_out_requires_a_token(): void
    {
        $this->postJson(route('api.v1.auth.logout'))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }
}
