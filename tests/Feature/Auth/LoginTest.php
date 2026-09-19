<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\OneTimeCodeNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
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
            'login' => 'ada@example.com',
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
            'login' => $user->email,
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
            'login' => 'ada@example.com',
            'password' => 'not-the-password',
        ])->assertStatus(422);

        $unknownAddress = $this->postJson(route('api.v1.auth.login'), [
            'login' => 'nobody@example.com',
            'password' => 'not-the-password',
        ])->assertStatus(422);

        $this->assertSame(
            $wrongPassword->json('errors.login'),
            $unknownAddress->json('errors.login'),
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
            'login' => 'ada@example.com',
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
                'login' => 'ada@example.com',
                'password' => 'wrong',
            ])->assertStatus(422);
        }

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'ada@example.com',
            'password' => 'wrong',
        ])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');
    }

    public function test_a_mobile_number_signs_in_however_it_is_written(): void
    {
        $user = User::factory()->customer()->withPhone('+8801712345678')->create(['password' => self::VALID_PASSWORD]);

        foreach (['01712345678', '8801712345678', '+880 1712-345678', '০১৭১২৩৪৫৬৭৮'] as $spelling) {
            $this->asFreshRequest()
                ->postJson(route('api.v1.auth.login'), [
                    'login' => $spelling,
                    'password' => self::VALID_PASSWORD,
                ])
                ->assertOk()
                ->assertJsonPath('data.user.id', $user->id)
                ->assertJsonPath('data.user.phone', '+8801712345678');
        }
    }

    public function test_every_spelling_of_a_number_shares_one_rate_limit(): void
    {
        User::factory()->withPhone('+8801712345678')->create(['password' => self::VALID_PASSWORD]);
        $limit = (int) config('security.rate_limits.login');
        $spellings = ['01712345678', '+8801712345678', '8801712345678'];

        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->postJson(route('api.v1.auth.login'), [
                'login' => $spellings[$attempt % 3],
                'password' => 'wrong',
            ])->assertStatus(422);
        }

        $this->postJson(route('api.v1.auth.login'), ['login' => '01712345678', 'password' => 'wrong'])
            ->assertStatus(429);
    }

    public function test_an_unverified_account_is_sent_a_code_instead_of_a_token(): void
    {
        Notification::fake();

        User::factory()->customer()->unverified()->create([
            'email' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
        ]);

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_NOT_VERIFIED')
            ->assertJsonMissingPath('data.token');

        Notification::assertSentTo(
            new AnonymousNotifiable,
            OneTimeCodeNotification::class,
            static fn (OneTimeCodeNotification $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'ada@example.com',
        );
    }

    public function test_an_unverified_account_with_the_wrong_password_reveals_nothing(): void
    {
        Notification::fake();

        User::factory()->customer()->unverified()->create([
            'email' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
        ]);

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'ada@example.com',
            'password' => 'not-the-password',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED');

        Notification::assertNothingSent();
    }

    public function test_an_account_created_through_google_cannot_sign_in_with_a_password(): void
    {
        User::factory()->customer()->viaGoogle()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'ada@example.com',
            'password' => '',
        ])->assertStatus(422);

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'ada@example.com',
            'password' => 'anything-at-all',
        ])->assertStatus(422)->assertJsonPath('errors.login.0', __('auth.failed'));
    }

    public function test_failed_sign_ins_are_recorded_in_the_security_log(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => self::VALID_PASSWORD]);

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'ada@example.com',
            'password' => 'wrong',
        ])->assertStatus(422);

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'security',
            'event' => 'login_failed',
            'subject_id' => $user->id,
        ]);
    }
}
