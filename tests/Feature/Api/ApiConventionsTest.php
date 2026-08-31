<?php

namespace Tests\Feature\Api;

use App\Models\User;
use RuntimeException;
use Tests\ApiTestCase;

class ApiConventionsTest extends ApiTestCase
{
    public function test_responses_carry_the_hardening_headers(): void
    {
        $response = $this->getJson(route('api.v1.me.show'));

        $response->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; sandbox")
            ->assertHeaderMissing('X-Powered-By');
    }

    public function test_hsts_is_withheld_over_plain_http_even_when_enabled(): void
    {
        config(['security.hsts.enabled' => true]);

        $this->getJson(route('api.v1.me.show'))
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_a_request_id_is_generated_and_echoed(): void
    {
        $response = $this->getJson(route('api.v1.me.show'));

        $requestId = $response->headers->get('X-Request-Id');

        $this->assertNotEmpty($requestId);
        $this->assertSame($requestId, $response->json('request_id'));
    }

    public function test_an_upstream_request_id_is_carried_through(): void
    {
        $this->withHeader('X-Request-Id', 'edge-0123456789')
            ->getJson(route('api.v1.me.show'))
            ->assertHeader('X-Request-Id', 'edge-0123456789')
            ->assertJsonPath('request_id', 'edge-0123456789');
    }

    public function test_a_malformed_upstream_request_id_is_replaced(): void
    {
        $response = $this->withHeader('X-Request-Id', 'not valid; drop table')
            ->getJson(route('api.v1.me.show'));

        $this->assertNotSame('not valid; drop table', $response->headers->get('X-Request-Id'));
        $this->assertNotEmpty($response->headers->get('X-Request-Id'));
    }

    public function test_responses_are_not_cacheable_by_default(): void
    {
        $user = User::factory()->customer()->create();

        $response = $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.me.show'))
            ->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_an_endpoint_may_opt_in_to_being_cached(): void
    {
        $this->app['router']->get('/api/v1/testing-catalogue', static fn () => response()
            ->json(['data' => []])
            ->header('Cache-Control', 'public, max-age=60'))->middleware('api');

        $response = $this->getJson('/api/v1/testing-catalogue')->assertOk();

        $this->assertStringContainsString('max-age=60', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_an_unknown_endpoint_answers_in_json(): void
    {
        $this->getJson('/api/v1/there-is-no-such-thing')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND')
            ->assertJsonPath('message', 'The requested resource was not found.');
    }

    public function test_the_wrong_verb_answers_in_json(): void
    {
        $this->postJson(route('api.v1.me.show'))
            ->assertStatus(405)
            ->assertJsonPath('code', 'METHOD_NOT_ALLOWED');
    }

    public function test_json_is_returned_even_without_an_accept_header(): void
    {
        $response = $this->get('/api/v1/me');

        $response->assertUnauthorized();
        $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertSame('UNAUTHENTICATED', $response->json('code'));
    }

    public function test_validation_failures_use_the_documented_shape(): void
    {
        $response = $this->postJson(route('api.v1.auth.login'), ['email' => 'not-an-address'])
            ->assertStatus(422);

        $response->assertJsonStructure(['message', 'code', 'request_id', 'errors' => ['email', 'password']]);
        $this->assertSame('VALIDATION_FAILED', $response->json('code'));
    }

    public function test_a_server_error_never_leaks_internals_when_debug_is_off(): void
    {
        config(['app.debug' => false]);

        $this->app['router']->get('/api/v1/testing-explosion', static function (): void {
            throw new RuntimeException('Database credentials are hunter2');
        })->middleware('api');

        $response = $this->getJson('/api/v1/testing-explosion')->assertStatus(500);

        $this->assertSame('An unexpected error occurred.', $response->json('message'));
        $this->assertSame('SERVER_ERROR', $response->json('code'));
        $this->assertNull($response->json('debug'));
        $this->assertStringNotContainsString('hunter2', (string) $response->getContent());
    }

    public function test_authenticated_traffic_is_rate_limited(): void
    {
        config(['security.rate_limits.api' => 2]);

        $user = User::factory()->customer()->create();
        $token = $this->tokenFor($user);

        $this->asFreshRequest()->withToken($token)->getJson(route('api.v1.me.show'))->assertOk();
        $this->asFreshRequest()->withToken($token)->getJson(route('api.v1.me.show'))->assertOk();

        $this->asFreshRequest()->withToken($token)
            ->getJson(route('api.v1.me.show'))
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }

    /**
     * Laravel's middleware priority runs authentication before `throttle`, so
     * without a limiter of its own ahead of it, a caller could probe protected
     * endpoints with invalid tokens indefinitely.
     */
    public function test_requests_that_never_authenticate_are_rate_limited(): void
    {
        config(['security.rate_limits.guest' => 2]);

        $this->getJson(route('api.v1.me.show'))->assertUnauthorized();
        $this->getJson(route('api.v1.me.show'))->assertUnauthorized();

        $this->getJson(route('api.v1.me.show'))
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }

    public function test_probing_with_an_invalid_token_is_rate_limited(): void
    {
        config(['security.rate_limits.guest' => 2]);

        foreach (range(1, 2) as $ignored) {
            $this->asFreshRequest()
                ->withToken('ecom_'.str_repeat('a', 40))
                ->getJson(route('api.v1.me.show'))
                ->assertUnauthorized();
        }

        $this->asFreshRequest()
            ->withToken('ecom_'.str_repeat('a', 40))
            ->getJson(route('api.v1.me.show'))
            ->assertStatus(429);
    }

    public function test_an_issued_token_reports_when_it_expires(): void
    {
        config(['sanctum.expiration' => 60]);

        $user = User::factory()->customer()->create(['password' => self::VALID_PASSWORD]);

        $expiresAt = $this->postJson(route('api.v1.auth.login'), [
            'email' => $user->email,
            'password' => self::VALID_PASSWORD,
        ])->assertOk()->json('data.token.expires_at');

        $this->assertNotNull($expiresAt, 'The client cannot know when to re-authenticate without this.');
        $this->assertEqualsWithDelta(
            now()->addHour()->timestamp,
            \Illuminate\Support\Carbon::parse($expiresAt)->timestamp,
            5,
        );
    }

    public function test_an_expired_token_is_refused(): void
    {
        config(['sanctum.expiration' => 60]);

        $user = User::factory()->customer()->create();
        $token = $this->tokenFor($user);

        $this->asFreshRequest()->withToken($token)->getJson(route('api.v1.me.show'))->assertOk();

        $this->travel(61)->minutes();

        $this->asFreshRequest()
            ->withToken($token)
            ->getJson(route('api.v1.me.show'))
            ->assertUnauthorized();
    }

    public function test_the_health_check_is_reachable(): void
    {
        $this->get('/up')->assertOk();
    }
}
