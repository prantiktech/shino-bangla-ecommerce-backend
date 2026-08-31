<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

class PasswordResetTest extends ApiTestCase
{
    public function test_a_reset_link_is_emailed(): void
    {
        Notification::fake();

        $user = User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.password.forgot'), ['email' => 'ada@example.com'])
            ->assertOk();

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_the_emailed_link_points_at_the_frontend(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);

        $actionUrl = (new ResetPassword('a-token'))->toMail($user)->actionUrl;

        $this->assertStringStartsWith(config('app.frontend_url').'/reset-password?', $actionUrl);
        $this->assertStringContainsString('token=a-token', $actionUrl);
        $this->assertStringContainsString('email=ada%40example.com', $actionUrl);
    }

    public function test_an_unknown_address_gets_the_same_answer_as_a_known_one(): void
    {
        Notification::fake();

        $known = $this->postJson(route('api.v1.auth.password.forgot'), ['email' => 'nobody@example.com']);

        User::factory()->create(['email' => 'ada@example.com']);

        $unknown = $this->postJson(route('api.v1.auth.password.forgot'), ['email' => 'ada@example.com']);

        $known->assertOk();
        $unknown->assertOk();
        $this->assertSame($known->json(), $unknown->json());
    }

    public function test_a_valid_token_sets_a_new_password_and_revokes_every_session(): void
    {
        Notification::fake();

        $user = User::factory()->customer()->create(['email' => 'ada@example.com']);
        $staleToken = $this->tokenFor($user, 'old-laptop');

        $this->postJson(route('api.v1.auth.password.forgot'), ['email' => 'ada@example.com'])->assertOk();

        $resetToken = null;
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use (&$resetToken): bool {
            $resetToken = $notification->token;

            return true;
        });

        $this->postJson(route('api.v1.auth.password.reset'), [
            'token' => $resetToken,
            'email' => 'ada@example.com',
            'password' => 'Rot4ted-Passw0rd!',
            'password_confirmation' => 'Rot4ted-Passw0rd!',
        ])->assertOk();

        $this->assertTrue(Hash::check('Rot4ted-Passw0rd!', $user->refresh()->password));
        $this->assertSame(0, $user->tokens()->count());

        $this->asFreshRequest()
            ->withToken($staleToken)
            ->getJson(route('api.v1.me.show'))
            ->assertUnauthorized();
    }

    public function test_an_invalid_token_is_rejected(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.password.reset'), [
            'token' => 'not-a-real-token',
            'email' => 'ada@example.com',
            'password' => 'Rot4ted-Passw0rd!',
            'password_confirmation' => 'Rot4ted-Passw0rd!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_the_new_password_must_satisfy_the_policy(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson(route('api.v1.auth.password.reset'), [
            'token' => 'irrelevant',
            'email' => 'ada@example.com',
            'password' => 'short',
            'password_confirmation' => 'short',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }
}
