<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Models\CourierAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * Setting couriers up in the back office: keys that are kept secret, couriers
 * that cannot be switched on half set up, and who may see any of it.
 */
class CourierSettingsTest extends ApiTestCase
{
    protected const string API_KEY = 'sf-api-key-0000-1111-2222-abcd';

    protected const string SECRET_KEY = 'sf-secret-9999-8888-7777-wxyz';

    protected function owner(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(PermissionName::CouriersView, PermissionName::CouriersUpdate)->create());
    }

    public function test_every_courier_is_listed_with_its_secret_keys_masked(): void
    {
        $token = $this->owner();

        $this->withToken($token)
            ->putJson(route('api.v1.admin.couriers.update', 'steadfast'), [
                'credentials' => ['api_key' => self::API_KEY, 'secret_key' => self::SECRET_KEY],
            ])
            ->assertOk();

        $response = $this->withToken($token)->getJson(route('api.v1.admin.couriers.index'))
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.courier', 'steadfast')
            ->assertJsonPath('data.0.is_configured', true)
            ->assertJsonPath('data.0.supports_sandbox', false)
            ->assertJsonPath('data.0.credentials.0.is_set', true)
            ->assertJsonPath('data.0.credentials.0.preview', '••••abcd')
            ->assertJsonPath('data.1.courier', 'pathao')
            ->assertJsonPath('data.1.is_configured', false)
            ->assertJsonPath('data.1.credentials.2.key', 'username')
            ->assertJsonPath('data.1.options.0.key', 'store_id')
            ->assertJsonPath('data.2.courier', 'redx');

        $this->assertStringNotContainsString(self::API_KEY, $response->getContent() ?: '');
        $this->assertStringNotContainsString(self::SECRET_KEY, $response->getContent() ?: '');

        // The webhook address is what the owner pastes into the courier's
        // panel, so it must not change from one visit to the next.
        $url = $response->json('data.1.webhook.url');
        $this->assertIsString($url);
        $this->assertStringContainsString('/api/v1/couriers/pathao/webhook/', $url);
        $this->withToken($token)->getJson(route('api.v1.admin.couriers.index'))->assertJsonPath('data.1.webhook.url', $url);
    }

    public function test_keys_are_stored_encrypted_and_kept_when_left_out(): void
    {
        $token = $this->owner();

        $this->withToken($token)->putJson(route('api.v1.admin.couriers.update', 'steadfast'), [
            'credentials' => ['api_key' => self::API_KEY, 'secret_key' => self::SECRET_KEY],
        ])->assertOk();

        $stored = DB::table('courier_accounts')->where('courier', 'steadfast')->value('credentials');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString(self::API_KEY, $stored);

        // The form sends back only what was typed over; empty means "keep".
        $this->withToken($token)->putJson(route('api.v1.admin.couriers.update', 'steadfast'), [
            'is_enabled' => true,
            'credentials' => ['api_key' => '', 'secret_key' => null],
        ])->assertOk()->assertJsonPath('data.is_enabled', true);

        $account = CourierAccount::query()->where('courier', 'steadfast')->sole();
        $this->assertSame(self::API_KEY, $account->credential('api_key'));
        $this->assertSame(self::SECRET_KEY, $account->credential('secret_key'));
    }

    public function test_a_courier_cannot_be_switched_on_until_it_is_set_up(): void
    {
        $token = $this->owner();

        $this->withToken($token)
            ->putJson(route('api.v1.admin.couriers.update', 'steadfast'), ['is_enabled' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_enabled');

        // Pathao also needs the pickup store it collects from.
        $this->withToken($token)
            ->putJson(route('api.v1.admin.couriers.update', 'pathao'), [
                'is_enabled' => true,
                'credentials' => ['client_id' => 'id', 'client_secret' => 'secret', 'username' => 'shop@example.com', 'password' => 'pass'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_enabled');

        $this->withToken($token)
            ->putJson(route('api.v1.admin.couriers.update', 'pathao'), [
                'is_enabled' => true,
                'is_sandbox' => true,
                'credentials' => ['client_id' => 'id', 'client_secret' => 'secret', 'username' => 'shop@example.com', 'password' => 'pass'],
                'options' => ['store_id' => 1234],
            ])
            ->assertOk()
            ->assertJsonPath('data.is_enabled', true)
            ->assertJsonPath('data.is_sandbox', true)
            ->assertJsonPath('data.options.0.value', 1234)
            ->assertJsonPath('data.credentials.2.preview', 'shop@example.com');
    }

    public function test_unknown_keys_and_a_test_mode_steadfast_does_not_have_are_refused(): void
    {
        $token = $this->owner();

        $this->withToken($token)
            ->putJson(route('api.v1.admin.couriers.update', 'steadfast'), ['credentials' => ['password' => 'x']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credentials');

        $this->withToken($token)
            ->putJson(route('api.v1.admin.couriers.update', 'steadfast'), ['is_sandbox' => true])
            ->assertOk()
            ->assertJsonPath('data.is_sandbox', false);

        $this->withToken($token)
            ->putJson(route('api.v1.admin.couriers.update', 'dhl'), [])
            ->assertNotFound();
    }

    public function test_changes_are_logged_by_which_key_changed_never_its_value(): void
    {
        $this->withToken($this->owner())->putJson(route('api.v1.admin.couriers.update', 'steadfast'), [
            'is_enabled' => true,
            'credentials' => ['api_key' => self::API_KEY, 'secret_key' => self::SECRET_KEY],
        ])->assertOk();

        $activity = Activity::query()->where('event', 'courier_updated')->sole();

        $this->assertSame(['api_key', 'secret_key'], $activity->properties?->get('keys_changed'));
        $this->assertSame(['is_enabled' => true], $activity->attribute_changes?->get('attributes'));
        $this->assertStringNotContainsString(self::API_KEY, (string) json_encode($activity->toArray()));
        $this->assertStringNotContainsString(self::SECRET_KEY, (string) json_encode($activity->toArray()));
    }

    public function test_checking_the_keys_asks_the_courier(): void
    {
        $token = $this->owner();

        $this->withToken($token)->putJson(route('api.v1.admin.couriers.update', 'steadfast'), [
            'credentials' => ['api_key' => self::API_KEY, 'secret_key' => self::SECRET_KEY],
        ])->assertOk();

        Http::fake(['*/get_balance' => Http::sequence()
            ->push(['status' => 200, 'current_balance' => 0])
            ->push(['message' => 'Unauthenticated.'], 401)]);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.couriers.check', 'steadfast'))
            ->assertOk()
            ->assertJsonPath('data.message', 'Steadfast accepted the keys.');

        Http::assertSent(static fn ($request): bool => $request->hasHeader('Api-Key', self::API_KEY)
            && $request->hasHeader('Secret-Key', self::SECRET_KEY));

        $this->withToken($token)
            ->postJson(route('api.v1.admin.couriers.check', 'steadfast'))
            ->assertStatus(502)
            ->assertJsonPath('code', 'COURIER_REQUEST_FAILED')
            ->assertJsonPath('message', 'Steadfast refused the request: the keys were not accepted. Check them under Couriers.');

        // A courier with no keys is not asked at all.
        $this->withToken($token)
            ->postJson(route('api.v1.admin.couriers.check', 'redx'))
            ->assertStatus(409)
            ->assertJsonPath('code', 'COURIER_UNAVAILABLE');
    }

    public function test_shipping_staff_see_which_couriers_are_on_but_never_their_keys(): void
    {
        $this->withToken($this->owner())->putJson(route('api.v1.admin.couriers.update', 'steadfast'), [
            'is_enabled' => true,
            'credentials' => ['api_key' => self::API_KEY, 'secret_key' => self::SECRET_KEY],
        ])->assertOk();

        $packer = $this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView, PermissionName::OrdersFulfil)->create());

        $this->asFreshRequest()->withToken($packer)
            ->getJson(route('api.v1.admin.couriers.available'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertExactJson(['data' => [[
                'courier' => 'steadfast',
                'label' => 'Steadfast',
                'is_sandbox' => false,
                'area_fields' => [],
            ]]]);

        $this->withToken($packer)->getJson(route('api.v1.admin.couriers.index'))->assertForbidden();
        $this->withToken($packer)->putJson(route('api.v1.admin.couriers.update', 'steadfast'), [])->assertForbidden();
        $this->withToken($packer)->postJson(route('api.v1.admin.couriers.check', 'steadfast'))->assertForbidden();
    }
}
