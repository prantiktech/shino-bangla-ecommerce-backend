<?php

namespace Tests\Feature\Auth;

use App\Enums\RoleName;
use App\Models\User;
use App\Notifications\OneTimeCodeNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

class RegistrationTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function registration(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Ada Lovelace',
            'login' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ];
    }

    public function test_registering_with_an_email_sends_a_code_and_issues_no_token(): void
    {
        $this->postJson(route('api.v1.auth.register'), $this->registration())
            ->assertAccepted()
            ->assertJsonPath('data.verification.channel', 'email')
            ->assertJsonPath('data.verification.destination', 'ad*@example.com')
            ->assertJsonPath('data.verification.expires_in_minutes', 5)
            ->assertJsonMissingPath('data.token');

        $user = User::query()->where('email', 'ada@example.com')->sole();

        $this->assertFalse($user->hasVerifiedContact());
        $this->assertTrue($user->hasRole(RoleName::Customer->value));
        $this->assertSame(0, $user->tokens()->count());

        Notification::assertSentTo(
            new AnonymousNotifiable,
            OneTimeCodeNotification::class,
            static fn (OneTimeCodeNotification $n, array $channels, AnonymousNotifiable $to): bool => $channels === ['mail']
                && $to->routes['mail'] === 'ada@example.com'
                && preg_match('/^\d{6}$/', $n->code) === 1,
        );
    }

    public function test_registering_with_a_mobile_number_sends_the_code_by_sms(): void
    {
        $this->postJson(route('api.v1.auth.register'), $this->registration(['login' => '01712-345678']))
            ->assertAccepted()
            ->assertJsonPath('data.verification.channel', 'phone')
            ->assertJsonPath('data.verification.destination', '+88017*****678');

        $user = User::query()->where('phone', '+8801712345678')->sole();

        $this->assertNull($user->email);

        Notification::assertSentTo(
            new AnonymousNotifiable,
            OneTimeCodeNotification::class,
            static fn (OneTimeCodeNotification $n, array $channels, AnonymousNotifiable $to): bool => $to->routes === ['sms' => '+8801712345678'],
        );
    }

    public function test_a_new_registration_carries_no_staff_permissions(): void
    {
        $this->postJson(route('api.v1.auth.register'), $this->registration())->assertAccepted();

        $user = User::query()->where('email', 'ada@example.com')->sole();

        $this->assertSame([], $user->effectivePermissionNames());
        $this->assertFalse($user->isStaff());
    }

    public function test_the_email_address_is_normalised_to_lower_case(): void
    {
        $this->postJson(route('api.v1.auth.register'), $this->registration(['login' => '  Ada@Example.COM ']))
            ->assertAccepted();

        $this->assertDatabaseHas('users', ['email' => 'ada@example.com']);
    }

    public function test_an_address_belonging_to_a_verified_account_is_rejected_regardless_of_case(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.register'), $this->registration(['login' => 'ADA@example.com']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['login']);

        Notification::assertNothingSent();
    }

    public function test_a_number_belonging_to_a_verified_account_is_rejected_in_any_spelling(): void
    {
        User::factory()->withPhone('+8801712345678')->create();

        $this->postJson(route('api.v1.auth.register'), $this->registration(['login' => '8801712345678']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['login']);
    }

    public function test_an_unverified_sign_up_cannot_hold_an_address_hostage(): void
    {
        $squatter = User::factory()->customer()->unverified()->create([
            'email' => 'ada@example.com',
            'name' => 'Squatter',
            'password' => 'Squatt3r-Passw0rd!',
        ]);
        $squatterToken = $this->tokenFor($squatter);

        $this->postJson(route('api.v1.auth.register'), $this->registration())->assertAccepted();

        $user = User::query()->where('email', 'ada@example.com')->sole();

        $this->assertSame($squatter->id, $user->id);
        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertTrue(password_verify(self::VALID_PASSWORD, (string) $user->password));

        $this->asFreshRequest()
            ->withToken($squatterToken)
            ->getJson(route('api.v1.me.show'))
            ->assertUnauthorized();
    }

    public function test_something_that_is_neither_an_email_nor_a_bangladeshi_number_is_rejected(): void
    {
        foreach (['ada', '12345', '+14155552671', '01212345678'] as $login) {
            $this->postJson(route('api.v1.auth.register'), $this->registration(['login' => $login]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['login']);
        }
    }

    public function test_a_customer_password_needs_only_four_characters_of_any_kind(): void
    {
        $this->postJson(route('api.v1.auth.register'), $this->registration([
            'password' => 'abc',
            'password_confirmation' => 'abc',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertDatabaseMissing('users', ['email' => 'ada@example.com']);

        // No capitals, digits or symbols needed.
        $this->postJson(route('api.v1.auth.register'), $this->registration([
            'password' => 'abcd',
            'password_confirmation' => 'abcd',
        ]))->assertAccepted();

        $this->assertDatabaseHas('users', ['email' => 'ada@example.com']);
    }

    public function test_registering_again_straight_away_does_not_send_another_message(): void
    {
        $this->postJson(route('api.v1.auth.register'), $this->registration())->assertAccepted();
        $this->postJson(route('api.v1.auth.register'), $this->registration())->assertAccepted();

        Notification::assertSentTimes(OneTimeCodeNotification::class, 1);
    }

    public function test_registration_is_rate_limited(): void
    {
        $limit = (int) config('security.rate_limits.register');

        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->postJson(route('api.v1.auth.register'), $this->registration([
                'login' => "user{$attempt}@example.com",
            ]))->assertAccepted();
        }

        $this->postJson(route('api.v1.auth.register'), $this->registration(['login' => 'one-more@example.com']))
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }
}
