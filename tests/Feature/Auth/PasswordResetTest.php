<?php

namespace Tests\Feature\Auth;

use App\Enums\OtpPurpose;
use App\Enums\PermissionName;
use App\Models\User;
use App\Notifications\OneTimeCodeNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

class PasswordResetTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function sentCode(): string
    {
        $code = null;

        Notification::assertSentOnDemand(
            OneTimeCodeNotification::class,
            function (OneTimeCodeNotification $notification) use (&$code): bool {
                $code = $notification->code;

                return $notification->purpose === OtpPurpose::PasswordReset;
            },
        );

        $this->assertIsString($code);

        return $code;
    }

    public function test_a_reset_code_is_sent_by_email(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.password.forgot'), ['login' => 'ada@example.com'])
            ->assertAccepted()
            ->assertJsonPath('data.verification.channel', 'email');

        $this->sentCode();
    }

    public function test_a_reset_code_is_sent_by_sms_to_a_phone_account(): void
    {
        User::factory()->withPhone('+8801812345678')->create();

        $this->postJson(route('api.v1.auth.password.forgot'), ['login' => '01812345678'])
            ->assertAccepted()
            ->assertJsonPath('data.verification.channel', 'phone');

        $this->sentCode();
    }

    public function test_an_unknown_address_gets_the_same_answer_as_a_known_one(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $known = $this->postJson(route('api.v1.auth.password.forgot'), ['login' => 'ada@example.com'])->assertAccepted();
        $unknown = $this->postJson(route('api.v1.auth.password.forgot'), ['login' => 'nobody@example.com'])->assertAccepted();

        $this->assertSame($known->json('message'), $unknown->json('message'));
        Notification::assertSentTimes(OneTimeCodeNotification::class, 1);
    }

    public function test_a_valid_code_sets_a_new_password_and_revokes_every_session(): void
    {
        $user = User::factory()->customer()->create(['email' => 'ada@example.com']);
        $token = $this->tokenFor($user);

        $this->postJson(route('api.v1.auth.password.forgot'), ['login' => 'ada@example.com'])->assertAccepted();

        $this->postJson(route('api.v1.auth.password.reset'), [
            'login' => 'ada@example.com',
            'code' => $this->sentCode(),
            'password' => 'N3w-Passw0rd-123!',
            'password_confirmation' => 'N3w-Passw0rd-123!',
        ])->assertOk();

        $this->assertTrue(Hash::check('N3w-Passw0rd-123!', $user->refresh()->password ?? ''));
        $this->assertSame(0, $user->tokens()->count());

        $this->asFreshRequest()
            ->withToken($token)
            ->getJson(route('api.v1.me.show'))
            ->assertUnauthorized();
    }

    public function test_resetting_verifies_an_account_that_never_was(): void
    {
        $user = User::factory()->customer()->unverified()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.password.forgot'), ['login' => 'ada@example.com'])->assertAccepted();

        $this->postJson(route('api.v1.auth.password.reset'), [
            'login' => 'ada@example.com',
            'code' => $this->sentCode(),
            'password' => 'N3w-Passw0rd-123!',
            'password_confirmation' => 'N3w-Passw0rd-123!',
        ])->assertOk();

        $this->assertTrue($user->refresh()->hasVerifiedContact());
    }

    public function test_an_invalid_code_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $originalHash = $user->password;

        $this->postJson(route('api.v1.auth.password.forgot'), ['login' => 'ada@example.com'])->assertAccepted();
        $code = $this->sentCode();

        $this->postJson(route('api.v1.auth.password.reset'), [
            'login' => 'ada@example.com',
            'code' => $code === '000000' ? '111111' : '000000',
            'password' => 'N3w-Passw0rd-123!',
            'password_confirmation' => 'N3w-Passw0rd-123!',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_INVALID');

        $this->assertSame($originalHash, $user->refresh()->password);
    }

    public function test_a_verification_code_cannot_be_used_to_reset_a_password(): void
    {
        $this->postJson(route('api.v1.auth.register'), [
            'name' => 'Ada',
            'login' => 'ada@example.com',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])->assertAccepted();

        $verificationCode = null;
        Notification::assertSentOnDemand(OneTimeCodeNotification::class, function (OneTimeCodeNotification $n) use (&$verificationCode): bool {
            $verificationCode = $n->code;

            return true;
        });

        $this->postJson(route('api.v1.auth.password.reset'), [
            'login' => 'ada@example.com',
            'code' => $verificationCode,
            'password' => 'N3w-Passw0rd-123!',
            'password_confirmation' => 'N3w-Passw0rd-123!',
        ])->assertJsonPath('code', 'OTP_INVALID');
    }

    public function test_a_customer_resets_to_any_password_of_four_characters(): void
    {
        $user = User::factory()->customer()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.password.reset'), [
            'login' => 'ada@example.com',
            'code' => '123456',
            'password' => 'abc',
            'password_confirmation' => 'abc',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->postJson(route('api.v1.auth.password.forgot'), ['login' => 'ada@example.com'])->assertAccepted();

        $this->postJson(route('api.v1.auth.password.reset'), [
            'login' => 'ada@example.com',
            'code' => $this->sentCode(),
            'password' => 'abcd',
            'password_confirmation' => 'abcd',
        ])->assertOk();

        $this->assertTrue(Hash::check('abcd', $user->refresh()->password ?? ''));
    }

    public function test_a_staff_account_still_needs_the_full_policy_once_the_code_is_proven(): void
    {
        $staff = User::factory()->create(['email' => 'karim@example.com']);
        $staff->assignRole($this->staffRole('packer', PermissionName::OrdersView));
        $originalHash = $staff->password;

        $this->postJson(route('api.v1.auth.password.forgot'), ['login' => 'karim@example.com'])->assertAccepted();

        $this->postJson(route('api.v1.auth.password.reset'), [
            'login' => 'karim@example.com',
            'code' => $this->sentCode(),
            'password' => 'abcd',
            'password_confirmation' => 'abcd',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password']);

        $this->assertSame($originalHash, $staff->refresh()->password);
    }
}
