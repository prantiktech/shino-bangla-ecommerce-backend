<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Tests\ApiTestCase;

class HealthTest extends ApiTestCase
{
    public function test_it_reports_healthy(): void
    {
        $this->getJson(route('api.v1.health'))
            ->assertOk()
            ->assertExactJson(['status' => 'healthy']);
    }

    public function test_it_needs_no_token(): void
    {
        $this->getJson(route('api.v1.health'))->assertOk();
    }

    public function test_a_token_does_not_change_the_answer(): void
    {
        $user = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.health'))
            ->assertOk()
            ->assertExactJson(['status' => 'healthy']);
    }

    public function test_a_deactivated_account_still_gets_an_answer(): void
    {
        $user = User::factory()->customer()->inactive()->create();

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.health'))
            ->assertOk()
            ->assertExactJson(['status' => 'healthy']);
    }

    public function test_the_answer_is_never_cached(): void
    {
        $this->getJson(route('api.v1.health'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_it_carries_a_request_id_like_every_other_response(): void
    {
        $this->getJson(route('api.v1.health'))
            ->assertOk()
            ->assertHeader('X-Request-Id');
    }
}
