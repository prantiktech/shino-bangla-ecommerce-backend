<?php

namespace Tests\Feature\Auth;

use App\Enums\RoleName;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\ApiTestCase;

class GoogleLoginTest extends ApiTestCase
{
    protected const string CLIENT_ID = 'store-client.apps.googleusercontent.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.google.client_id' => self::CLIENT_ID]);
    }

    /**
     * Make Google's tokeninfo endpoint vouch for these claims.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function googleSays(array $overrides = []): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response($overrides + [
                'aud' => self::CLIENT_ID,
                'iss' => 'https://accounts.google.com',
                'exp' => (string) (time() + 3600),
                'sub' => '110248495921238986420',
                'email' => 'Ada@Gmail.com',
                'email_verified' => 'true',
                'name' => 'Ada Lovelace',
                'picture' => 'https://lh3.googleusercontent.com/a/photo.jpg',
            ]),
        ]);
    }

    public function test_a_new_google_user_gets_an_account_without_a_password(): void
    {
        $this->googleSays();

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 'header.payload.signature'])
            ->assertCreated()
            ->assertJsonPath('data.token.token_type', 'Bearer')
            ->assertJsonPath('data.user.email', 'ada@gmail.com')
            ->assertJsonPath('data.user.email_verified', true)
            ->assertJsonPath('data.user.has_password', false)
            ->assertJsonPath('data.user.google_linked', true)
            ->assertJsonPath('data.user.avatar_url', 'https://lh3.googleusercontent.com/a/photo.jpg');

        $user = User::query()->where('email', 'ada@gmail.com')->sole();

        $this->assertNull($user->password);
        $this->assertTrue($user->hasRole(RoleName::Customer->value));
    }

    public function test_signing_in_again_reuses_the_same_account(): void
    {
        $this->googleSays();

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 't'])->assertCreated();
        $this->postJson(route('api.v1.auth.google'), ['id_token' => 't'])->assertOk();

        $this->assertSame(1, User::query()->count());
    }

    public function test_an_existing_verified_account_with_the_same_email_is_linked_not_duplicated(): void
    {
        $user = User::factory()->customer()->create(['email' => 'ada@gmail.com', 'password' => self::VALID_PASSWORD]);
        $this->googleSays();

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 't'])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.has_password', true);

        $this->assertSame('110248495921238986420', $user->refresh()->google_id);
    }

    public function test_an_unverified_account_set_up_in_advance_is_wiped_before_being_handed_over(): void
    {
        $attacker = User::factory()->customer()->unverified()->create([
            'email' => 'ada@gmail.com',
            'password' => 'Att4cker-Passw0rd!',
        ]);
        $attackerToken = $this->tokenFor($attacker);
        $this->googleSays();

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 't'])->assertOk();

        $attacker->refresh();
        $this->assertNull($attacker->password, 'The password set by whoever created the account must not survive.');
        $this->assertNotNull($attacker->email_verified_at);

        $this->asFreshRequest()
            ->withToken($attackerToken)
            ->getJson(route('api.v1.me.show'))
            ->assertUnauthorized();
    }

    public function test_a_token_issued_for_another_application_is_refused(): void
    {
        $this->googleSays(['aud' => 'someone-elses-app.apps.googleusercontent.com']);

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 't'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'SOCIAL_TOKEN_INVALID');

        $this->assertSame(0, User::query()->count());
    }

    public function test_an_unverified_google_email_is_refused(): void
    {
        $this->googleSays(['email_verified' => 'false']);

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 't'])
            ->assertJsonPath('code', 'SOCIAL_TOKEN_INVALID');
    }

    public function test_an_expired_or_forged_token_is_refused(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_token'], 400)]);

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 'forged'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'SOCIAL_TOKEN_INVALID');
    }

    public function test_a_deactivated_account_cannot_sign_in_with_google(): void
    {
        User::factory()->customer()->inactive()->create(['email' => 'ada@gmail.com']);
        $this->googleSays();

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 't'])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    public function test_google_sign_in_answers_503_until_it_is_configured(): void
    {
        config(['services.google.client_id' => null]);
        Http::fake();

        $this->postJson(route('api.v1.auth.google'), ['id_token' => 't'])
            ->assertStatus(503)
            ->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

        Http::assertNothingSent();
    }
}
