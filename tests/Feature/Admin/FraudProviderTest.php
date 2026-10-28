<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * The FraudChecker service behind the Fraud check button: its key entered
 * from the back office and kept secret, and its answers turned into the
 * figures the tab shows.
 */
class FraudProviderTest extends ApiTestCase
{
    protected const string API_KEY = 'fc-test-key-0000-1111-2222-abcd';

    protected const string API_URL = 'https://fraudchecker.link/api/v1/qc/';

    protected function owner(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(PermissionName::FraudView, PermissionName::FraudUpdate)->create());
    }

    protected function connect(string $token): void
    {
        $this->withToken($token)->putJson(route('api.v1.admin.fraud-providers.update', 'fraudchecker'), [
            'is_enabled' => true,
            'credentials' => ['api_url' => self::API_URL, 'api_key' => self::API_KEY],
        ])->assertOk();
    }

    public function test_the_key_is_entered_masked_and_stored_encrypted(): void
    {
        $token = $this->owner();

        $this->withToken($token)->getJson(route('api.v1.admin.fraud-providers.index'))
            ->assertOk()
            ->assertJsonPath('data.0.provider', 'fraudchecker')
            ->assertJsonPath('data.0.label', 'FraudChecker')
            ->assertJsonPath('data.0.is_configured', false)
            ->assertJsonPath('data.0.credentials.0.key', 'api_url')
            ->assertJsonPath('data.0.credentials.0.is_secret', false)
            ->assertJsonPath('data.0.credentials.0.is_set', false)
            ->assertJsonPath('data.0.credentials.0.default', self::API_URL)
            ->assertJsonPath('data.0.credentials.1.key', 'api_key')
            ->assertJsonPath('data.0.credentials.1.is_set', false);

        // Not with only one of the two.
        $this->withToken($token)
            ->putJson(route('api.v1.admin.fraud-providers.update', 'fraudchecker'), [
                'is_enabled' => true,
                'credentials' => ['api_key' => self::API_KEY],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('is_enabled');

        // The key is sent to the address, so it must be https.
        foreach (['http://fraudchecker.link/api/v1/qc/', 'fraudchecker.link', 'ftp://fraudchecker.link'] as $address) {
            $this->withToken($token)
                ->putJson(route('api.v1.admin.fraud-providers.update', 'fraudchecker'), ['credentials' => ['api_url' => $address]])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('credentials.api_url');
        }

        $this->connect($token);

        $response = $this->withToken($token)->getJson(route('api.v1.admin.fraud-providers.index'))
            ->assertOk()
            ->assertJsonPath('data.0.is_enabled', true)
            ->assertJsonPath('data.0.is_configured', true)
            ->assertJsonPath('data.0.credentials.0.preview', self::API_URL)
            ->assertJsonPath('data.0.credentials.1.preview', '••••abcd');

        $this->assertStringNotContainsString(self::API_KEY, $response->getContent() ?: '');

        $stored = DB::table('fraud_check_accounts')->value('credentials');
        $this->assertIsString($stored);
        $this->assertStringNotContainsString(self::API_KEY, $stored);

        // An empty key keeps the saved one.
        $this->withToken($token)
            ->putJson(route('api.v1.admin.fraud-providers.update', 'fraudchecker'), ['credentials' => ['api_key' => '']])
            ->assertOk()
            ->assertJsonPath('data.is_configured', true);

        $activity = Activity::query()->where('event', 'fraud_provider_updated')->firstOrFail();
        $this->assertSame(['api_url', 'api_key'], $activity->properties?->get('keys_changed'));
        $this->assertStringNotContainsString(self::API_KEY, (string) json_encode($activity->toArray()));
    }

    public function test_only_staff_with_fraud_permissions_see_or_change_it(): void
    {
        $viewer = $this->tokenFor(User::factory()->withPermissions(PermissionName::FraudView)->create());

        $this->withToken($viewer)->getJson(route('api.v1.admin.fraud-providers.index'))->assertOk();
        $this->withToken($viewer)
            ->putJson(route('api.v1.admin.fraud-providers.update', 'fraudchecker'), ['is_enabled' => false])
            ->assertForbidden();

        $this->asFreshRequest()->withToken($this->tokenFor(User::factory()->withPermissions(PermissionName::OrdersView)->create()))
            ->getJson(route('api.v1.admin.fraud-providers.index'))
            ->assertForbidden();
    }

    public function test_the_button_asks_fraudchecker_and_shows_its_figures(): void
    {
        // The shape FraudChecker really answers with: no success flag, rate or risk wording.
        Http::fake(['fraudchecker.link/*' => Http::response([
            'mobile_number' => '01712345678',
            'total_parcels' => 18,
            'total_delivered' => 16,
            'total_cancel' => 2,
            'apis' => [
                'Pathao' => ['courier_name' => 'Pathao', 'total_parcels' => 10, 'total_delivered_parcels' => 9, 'total_cancelled_parcels' => 1],
                'CarryBee' => ['courier_name' => 'Carrybee', 'total_parcels' => 0, 'total_delivered_parcels' => 0, 'total_cancelled_parcels' => 0, 'status' => 'found'],
                'Steadfast' => ['courier_name' => 'Steadfast', 'total_parcels' => 8, 'total_delivered_parcels' => 7, 'total_cancelled_parcels' => 1],
            ],
        ])]);

        $token = $this->owner();
        $this->connect($token);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.fraud-check.lookup', ['phone' => '01712345678']))
            ->assertOk()
            ->assertJsonPath('data.provider', ['connected' => true, 'checked' => false]);

        Http::assertNothingSent();

        $this->withToken($token)
            ->getJson(route('api.v1.admin.fraud-check.lookup', ['phone' => '+8801712345678', 'provider' => 1]))
            ->assertOk()
            ->assertJsonPath('data.provider.name', 'FraudChecker')
            ->assertJsonPath('data.provider.total', 18)
            ->assertJsonPath('data.provider.delivered', 16)
            ->assertJsonPath('data.provider.returned', 2)
            ->assertJsonPath('data.provider.success_rate', 89)
            ->assertJsonPath('data.provider.risk', null)
            ->assertJsonPath('data.provider.couriers', [
                ['name' => 'Pathao', 'total' => 10, 'delivered' => 9, 'returned' => 1],
                ['name' => 'Carrybee', 'total' => 0, 'delivered' => 0, 'returned' => 0],
                ['name' => 'Steadfast', 'total' => 8, 'delivered' => 7, 'returned' => 1],
            ]);

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'GET'
            && str_starts_with($request->url(), self::API_URL.'?')
            && $request['phone'] === '01712345678'
            && $request['api_key'] === self::API_KEY);
    }

    public function test_a_refusal_or_silence_is_reported_without_the_key(): void
    {
        $token = $this->owner();
        $this->connect($token);
        $lookup = route('api.v1.admin.fraud-check.lookup', ['phone' => '01712345678', 'provider' => 1]);

        Http::fake(['fraudchecker.link/*' => Http::sequence()
            ->push(['success' => false, 'message' => 'Insufficient balance'])
            ->push(['success' => false, 'message' => 'Invalid API key'], 401)
            ->pushFailedConnection()
            ->push('<html>Maintenance</html>')]);

        $response = $this->withToken($token)->getJson($lookup)
            ->assertStatus(503)
            ->assertJsonPath('code', 'FRAUD_CHECK_UNAVAILABLE')
            ->assertJsonPath('message', 'FraudChecker: Insufficient balance');
        $this->assertStringNotContainsString(self::API_KEY, $response->getContent() ?: '');

        $this->withToken($token)->getJson($lookup)
            ->assertStatus(503)
            ->assertJsonPath('message', 'FraudChecker did not accept the API key. Check it under Fraud check settings.');

        $response = $this->withToken($token)->getJson($lookup)
            ->assertStatus(503)
            ->assertJsonPath('message', 'FraudChecker did not answer. Try again in a minute.');
        $this->assertStringNotContainsString(self::API_KEY, $response->getContent() ?: '');

        // A 200 that carries no parcel figures is not a report.
        $this->withToken($token)->getJson($lookup)
            ->assertStatus(503)
            ->assertJsonPath('message', 'FraudChecker could not check this number right now.');
    }

    public function test_switching_it_off_disconnects_the_button(): void
    {
        $token = $this->owner();
        $this->connect($token);

        $this->withToken($token)
            ->putJson(route('api.v1.admin.fraud-providers.update', 'fraudchecker'), ['is_enabled' => false])
            ->assertOk();

        $this->withToken($token)
            ->getJson(route('api.v1.admin.fraud-check.lookup', ['phone' => '01712345678', 'provider' => 1]))
            ->assertStatus(503)
            ->assertJsonPath('code', 'FRAUD_CHECK_UNAVAILABLE');
    }
}
