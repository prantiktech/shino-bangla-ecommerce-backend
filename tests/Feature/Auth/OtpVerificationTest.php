<?php

namespace Tests\Feature\Auth;

use App\Enums\ContactChannel;
use App\Events\ContactVerified;
use App\Models\OtpCode;
use App\Models\User;
use App\Notifications\OneTimeCodeNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

class OtpVerificationTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * Register, and return the code that was sent.
     */
    protected function register(string $login = 'ada@example.com'): string
    {
        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada Lovelace',
            'login' => $login,
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])->assertAccepted();

        return $this->lastCode();
    }

    protected function lastCode(): string
    {
        $code = null;

        Notification::assertSentOnDemand(
            OneTimeCodeNotification::class,
            function (OneTimeCodeNotification $notification) use (&$code): bool {
                $code = $notification->code;

                return true;
            },
        );

        $this->assertIsString($code);

        return $code;
    }

    protected function wrongCode(string $code): string
    {
        return str_pad((string) (((int) $code + 1) % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    public function test_the_code_verifies_the_account_and_signs_it_in(): void
    {
        Event::fake([ContactVerified::class]);
        $code = $this->register();

        $this->postJson(route('api.v1.auth.otp.verify'), [
            'login' => 'ada@example.com',
            'code' => $code,
            'device_name' => 'Pixel',
        ])
            ->assertOk()
            ->assertJsonPath('data.token.token_type', 'Bearer')
            ->assertJsonPath('data.user.email_verified', true);

        $user = User::query()->where('email', 'ada@example.com')->sole();

        $this->assertTrue($user->hasVerifiedContact());
        $this->assertSame('Pixel', $user->tokens()->sole()->name);

        Event::assertDispatched(
            ContactVerified::class,
            static fn (ContactVerified $event): bool => $event->user->is($user) && $event->channel === ContactChannel::Email,
        );
    }

    public function test_a_phone_account_is_verified_with_the_number_in_any_spelling(): void
    {
        $code = $this->register('01712345678');

        $this->postJson(route('api.v1.auth.otp.verify'), [
            'login' => '+880 1712 345678',
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('data.user.phone', '+8801712345678')
            ->assertJsonPath('data.user.phone_verified', true);
    }

    public function test_after_verifying_the_password_signs_in(): void
    {
        $code = $this->register();

        $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $code])->assertOk();

        $this->postJson(route('api.v1.auth.login'), [
            'login' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
        ])->assertOk();
    }

    /**
     * The stand-in code exists because there is no SMS gateway yet: a real
     * code cannot reach anybody's handset, so sign-up by phone could not be
     * tried at all without it.
     */
    public function test_the_stand_in_code_verifies_a_mobile_number_while_there_is_no_sms_gateway(): void
    {
        config(['security.otp.master_code' => '123456']);

        $this->register('01712345678');

        $this->postJson(route('api.v1.auth.otp.verify'), [
            'login' => '01712345678',
            'code' => '123456',
        ])->assertOk()->assertJsonPath('data.user.phone_verified', true);

        $this->assertDatabaseHas('activity_log', ['event' => 'otp_master_code_used']);
    }

    public function test_the_stand_in_code_does_not_work_for_an_email_address(): void
    {
        config(['security.otp.master_code' => '123456']);

        $this->register('ada@example.com');

        // Email has a working delivery route, so it has no reason to be
        // exempt - and exempting it would open every account with an address.
        $this->postJson(route('api.v1.auth.otp.verify'), [
            'login' => 'ada@example.com',
            'code' => '123456',
        ])->assertUnprocessable()->assertJsonPath('code', 'OTP_INVALID');
    }

    public function test_the_stand_in_code_is_ignored_in_production(): void
    {
        config(['security.otp.master_code' => '123456']);
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->register('01712345678');

        $this->postJson(route('api.v1.auth.otp.verify'), [
            'login' => '01712345678',
            'code' => '123456',
        ])->assertUnprocessable()->assertJsonPath('code', 'OTP_INVALID');
    }

    public function test_without_a_stand_in_code_configured_nothing_changes(): void
    {
        config(['security.otp.master_code' => '']);

        $code = $this->register('01712345678');

        $this->postJson(route('api.v1.auth.otp.verify'), [
            'login' => '01712345678',
            'code' => '123456',
        ])->assertUnprocessable();

        $this->postJson(route('api.v1.auth.otp.verify'), [
            'login' => '01712345678',
            'code' => $code,
        ])->assertOk();
    }

    public function test_a_wrong_code_is_rejected(): void
    {
        $code = $this->register();

        $this->postJson(route('api.v1.auth.otp.verify'), [
            'login' => 'ada@example.com',
            'code' => $this->wrongCode($code),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_INVALID');

        $this->assertFalse(User::query()->where('email', 'ada@example.com')->sole()->hasVerifiedContact());
    }

    public function test_the_code_dies_after_too_many_wrong_guesses(): void
    {
        $code = $this->register();
        $maxAttempts = (int) config('security.otp.max_attempts');

        for ($guess = 1; $guess < $maxAttempts; $guess++) {
            $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $this->wrongCode($code)])
                ->assertJsonPath('code', 'OTP_INVALID');
        }

        $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $this->wrongCode($code)])
            ->assertJsonPath('code', 'OTP_ATTEMPTS_EXCEEDED');

        // Even the right code is useless now.
        $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $code])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_INVALID');
    }

    public function test_an_expired_code_is_rejected(): void
    {
        $code = $this->register();

        $this->travel((int) config('security.otp.ttl_minutes') + 1)->minutes();

        $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $code])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_EXPIRED');
    }

    public function test_a_code_works_only_once(): void
    {
        $code = $this->register();

        $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $code])->assertOk();

        $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $code])
            ->assertJsonPath('code', 'OTP_INVALID');
    }

    public function test_only_the_latest_code_works(): void
    {
        $first = $this->register();

        $this->travel(2)->minutes();

        $this->postJson(route('api.v1.auth.otp.resend'), ['login' => 'ada@example.com'])->assertAccepted();
        $second = $this->lastCode();

        if ($first !== $second) {
            $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $first])
                ->assertJsonPath('code', 'OTP_INVALID');
        }

        $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'ada@example.com', 'code' => $second])->assertOk();
    }

    public function test_a_code_sent_to_one_address_does_not_verify_another(): void
    {
        $code = $this->register('ada@example.com');

        User::factory()->customer()->unverified()->create(['email' => 'eve@example.com']);

        $this->postJson(route('api.v1.auth.otp.verify'), ['login' => 'eve@example.com', 'code' => $code])
            ->assertJsonPath('code', 'OTP_INVALID');
    }

    public function test_codes_are_never_stored_in_plain_text(): void
    {
        $code = $this->register();

        $stored = OtpCode::query()->sole();

        $this->assertNotSame($code, $stored->code_hash);
        $this->assertStringNotContainsString($code, (string) json_encode($stored->getAttributes()));
    }

    public function test_resending_too_soon_is_refused_with_a_retry_after(): void
    {
        $this->register();

        $this->postJson(route('api.v1.auth.otp.resend'), ['login' => 'ada@example.com'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'OTP_COOLDOWN')
            ->assertHeader('Retry-After');
    }

    public function test_resending_answers_the_same_for_an_unknown_address(): void
    {
        $known = $this->register('ada@example.com');
        $this->assertNotSame('', $known);

        $this->travel(2)->minutes();

        $forKnown = $this->postJson(route('api.v1.auth.otp.resend'), ['login' => 'ada@example.com'])->assertAccepted();
        $forUnknown = $this->postJson(route('api.v1.auth.otp.resend'), ['login' => 'nobody@example.com'])->assertAccepted();

        $this->assertSame($forKnown->json('message'), $forUnknown->json('message'));
    }

    public function test_no_verification_code_is_sent_to_an_already_verified_account(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.otp.resend'), ['login' => 'ada@example.com'])->assertAccepted();

        Notification::assertNothingSent();
    }

    public function test_the_hourly_cap_applies_even_after_the_cooldown(): void
    {
        $this->register();
        $cap = (int) config('security.otp.max_per_hour');

        for ($sent = 1; $sent < $cap; $sent++) {
            $this->travel(61)->seconds();
            $this->postJson(route('api.v1.auth.otp.resend'), ['login' => 'ada@example.com'])->assertAccepted();
        }

        $this->travel(61)->seconds();

        $this->postJson(route('api.v1.auth.otp.resend'), ['login' => 'ada@example.com'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'OTP_COOLDOWN');
    }
}
