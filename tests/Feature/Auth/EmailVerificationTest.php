<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\ApiTestCase;

class EmailVerificationTest extends ApiTestCase
{
    public function test_a_signed_link_verifies_the_address_without_a_token(): void
    {
        Event::fake([Verified::class]);

        $user = User::factory()->unverified()->create();

        $this->getJson($this->verificationUrlFor($user))
            ->assertOk()
            ->assertJsonPath('message', 'Email address verified.');

        $this->assertTrue($user->refresh()->hasVerifiedEmail());
        Event::assertDispatched(Verified::class);
    }

    public function test_a_link_with_a_tampered_hash_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();

        $url = URL::temporarySignedRoute('api.v1.auth.email.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1('someone-elses@example.com'),
        ]);

        $this->getJson($url)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->assertFalse($user->refresh()->hasVerifiedEmail());
    }

    public function test_an_unsigned_link_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();

        $this->getJson(route('api.v1.auth.email.verify', [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]))->assertForbidden();

        $this->assertFalse($user->refresh()->hasVerifiedEmail());
    }

    public function test_an_expired_link_is_rejected(): void
    {
        $user = User::factory()->unverified()->create();
        $url = $this->verificationUrlFor($user);

        $this->travel(2)->hours();

        $this->getJson($url)->assertForbidden();

        $this->assertFalse($user->refresh()->hasVerifiedEmail());
    }

    public function test_verifying_twice_is_harmless(): void
    {
        $user = User::factory()->unverified()->create();
        $url = $this->verificationUrlFor($user);

        $this->getJson($url)->assertOk();

        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('message', 'This email address is already verified.');
    }

    public function test_the_emailed_link_points_at_the_frontend_and_carries_the_signed_api_url(): void
    {
        $user = User::factory()->unverified()->create();

        $actionUrl = (new VerifyEmail)->toMail($user)->actionUrl;

        $this->assertStringStartsWith(config('app.frontend_url').'/verify-email?', $actionUrl);

        parse_str((string) parse_url($actionUrl, PHP_URL_QUERY), $query);

        $this->assertArrayHasKey('verify_url', $query);
        $this->assertIsString($query['verify_url']);
        $this->assertStringContainsString('/api/v1/auth/email/verify/', $query['verify_url']);

        // The frontend forwards the URL verbatim, so it must work as given.
        $this->getJson($query['verify_url'])->assertOk();
    }

    public function test_resending_requires_authentication(): void
    {
        $this->postJson(route('api.v1.auth.email.resend'))
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_an_authenticated_user_can_request_a_new_link(): void
    {
        Notification::fake();

        $user = User::factory()->customer()->unverified()->create();

        $this->withToken($this->tokenFor($user))
            ->postJson(route('api.v1.auth.email.resend'))
            ->assertOk();

        Notification::assertSentTo($user, VerifyEmail::class);
    }

    public function test_no_link_is_sent_to_an_already_verified_address(): void
    {
        Notification::fake();

        $user = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($user))
            ->postJson(route('api.v1.auth.email.resend'))
            ->assertOk();

        Notification::assertNothingSent();
    }

    protected function verificationUrlFor(User $user): string
    {
        return URL::temporarySignedRoute('api.v1.auth.email.verify', now()->addHour(), [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);
    }
}
