<?php

namespace Tests\Feature\Api;

use App\Enums\ContactChannel;
use App\Events\ContactVerified;
use App\Models\User;
use App\Notifications\OneTimeCodeNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

class ContactChangeTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function sentCode(): string
    {
        $code = null;

        Notification::assertSentOnDemand(OneTimeCodeNotification::class, function (OneTimeCodeNotification $n) use (&$code): bool {
            $code = $n->code;

            return true;
        });

        $this->assertIsString($code);

        return $code;
    }

    public function test_a_new_email_address_replaces_the_old_one_once_its_code_is_entered(): void
    {
        $user = User::factory()->customer()->create(['email' => 'ada@example.com']);
        $token = $this->tokenFor($user);

        $this->withToken($token)
            ->postJson(route('api.v1.me.contact.store'), ['login' => 'Ada.Lovelace@Example.com'])
            ->assertAccepted()
            ->assertJsonPath('data.verification.channel', 'email');

        // Nothing changes until the code is entered.
        $this->assertSame('ada@example.com', $user->refresh()->email);

        $this->withToken($token)
            ->postJson(route('api.v1.me.contact.verify'), [
                'login' => 'ada.lovelace@example.com',
                'code' => $this->sentCode(),
            ])
            ->assertOk()
            ->assertJsonPath('data.email', 'ada.lovelace@example.com')
            ->assertJsonPath('data.email_verified', true);

        $activity = Activity::query()->where('event', 'contact_changed')->sole();
        $this->assertSame(
            ['old' => ['email' => 'ada@example.com'], 'attributes' => ['email' => 'ada.lovelace@example.com']],
            $activity->attribute_changes?->toArray(),
        );
    }

    public function test_a_mobile_number_can_be_added_to_an_email_account(): void
    {
        Event::fake([ContactVerified::class]);
        $user = User::factory()->customer()->create(['email' => 'ada@example.com']);
        $token = $this->tokenFor($user);

        $this->withToken($token)
            ->postJson(route('api.v1.me.contact.store'), ['login' => '01912345678'])
            ->assertAccepted()
            ->assertJsonPath('data.verification.channel', 'phone');

        $this->withToken($token)
            ->postJson(route('api.v1.me.contact.verify'), ['login' => '01912345678', 'code' => $this->sentCode()])
            ->assertOk()
            ->assertJsonPath('data.email', 'ada@example.com')
            ->assertJsonPath('data.phone', '+8801912345678')
            ->assertJsonPath('data.phone_verified', true);

        Event::assertDispatched(ContactVerified::class, static fn (ContactVerified $e): bool => $e->channel === ContactChannel::Phone);
    }

    public function test_a_code_started_by_one_account_cannot_be_completed_by_another(): void
    {
        $ada = User::factory()->customer()->create();
        $eve = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($ada))
            ->postJson(route('api.v1.me.contact.store'), ['login' => 'new@example.com'])
            ->assertAccepted();

        $this->asFreshRequest()
            ->withToken($this->tokenFor($eve))
            ->postJson(route('api.v1.me.contact.verify'), ['login' => 'new@example.com', 'code' => $this->sentCode()])
            ->assertJsonPath('code', 'OTP_INVALID');

        $this->assertNotSame('new@example.com', $eve->refresh()->email);
    }

    public function test_an_address_already_used_by_another_account_is_rejected(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $user = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($user))
            ->postJson(route('api.v1.me.contact.store'), ['login' => 'taken@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['login']);

        Notification::assertNothingSent();
    }

    public function test_the_current_address_is_rejected_as_a_change(): void
    {
        $user = User::factory()->customer()->create(['email' => 'ada@example.com']);

        $this->withToken($this->tokenFor($user))
            ->postJson(route('api.v1.me.contact.store'), ['login' => 'ADA@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['login']);
    }

    public function test_changing_contact_details_requires_authentication(): void
    {
        $this->postJson(route('api.v1.me.contact.store'), ['login' => 'new@example.com'])->assertUnauthorized();
    }
}
