<?php

namespace Tests\Feature\Api;

use App\Enums\PermissionName;
use App\Enums\SettingKey;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

class SettingsTest extends ApiTestCase
{
    public function test_the_storefront_reads_public_settings_without_signing_in(): void
    {
        $this->getJson(route('api.v1.settings.public'))
            ->assertOk()
            ->assertJsonPath('data.store_name', config('app.name'))
            ->assertJsonPath('data.cod_enabled', true)
            ->assertJsonPath('data.bank_transfer_enabled', false)
            ->assertJsonPath('data.logo_url', null);
    }

    public function test_public_settings_never_include_internal_values(): void
    {
        $data = $this->getJson(route('api.v1.settings.public'))->assertOk()->json('data');

        foreach (SettingKey::cases() as $key) {
            if (! $key->isPublic()) {
                $this->assertArrayNotHasKey($key->value, $data, "{$key->value} must not be public.");
            }
        }
    }

    public function test_anonymous_callers_may_cache_public_settings(): void
    {
        $response = $this->getJson(route('api.v1.settings.public'))->assertOk();

        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=300', $cacheControl);
        $this->assertStringContainsString('s-maxage=600', $cacheControl);
        $this->assertStringNotContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('Authorization', implode(',', $response->headers->all('vary')));
    }

    public function test_an_identified_caller_is_never_served_a_publicly_cacheable_response(): void
    {
        $user = User::factory()->customer()->create();

        $response = $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.settings.public'))
            ->assertOk();

        $cacheControl = (string) $response->headers->get('Cache-Control');

        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);
    }

    public function test_staff_with_settings_view_read_every_setting(): void
    {
        $user = User::factory()->withPermissions(PermissionName::SettingsView)->create();

        $response = $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.admin.settings.show'))
            ->assertOk()
            ->assertJsonPath('data.default_vat_rate_bp', 0)
            ->assertJsonPath('data.low_stock_threshold', 5)
            ->assertJsonPath('data.order_payment_timeout_minutes', 30);

        $this->assertSame(
            array_map(static fn (SettingKey $key): string => $key->value, SettingKey::cases()),
            array_keys($response->json('data')),
        );
    }

    public function test_reading_settings_requires_the_permission(): void
    {
        $user = User::factory()->withPermissions(PermissionName::OrdersView)->create();

        $this->withToken($this->tokenFor($user))
            ->getJson(route('api.v1.admin.settings.show'))
            ->assertForbidden();
    }

    public function test_customers_cannot_reach_the_back_office_settings(): void
    {
        $user = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.admin.settings.update'), ['store_name' => 'Hijacked'])
            ->assertForbidden();
    }

    public function test_an_administrator_changes_settings_and_the_storefront_sees_them_at_once(): void
    {
        $user = User::factory()->withPermissions(PermissionName::SettingsUpdate)->create();

        // Warm the cache, so the test proves the update invalidates it.
        $this->getJson(route('api.v1.settings.public'))->assertJsonPath('data.cod_enabled', true);

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.admin.settings.update'), [
                'store_name' => 'অগ্নি সেফটি শপ',
                'default_vat_rate_bp' => 1500,
                'cod_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.store_name', 'অগ্নি সেফটি শপ')
            ->assertJsonPath('data.default_vat_rate_bp', 1500)
            ->assertJsonPath('data.cod_enabled', false);

        $this->asFreshRequest()
            ->withoutToken()
            ->getJson(route('api.v1.settings.public'))
            ->assertJsonPath('data.store_name', 'অগ্নি সেফটি শপ')
            ->assertJsonPath('data.cod_enabled', false);
    }

    public function test_setting_changes_are_recorded_in_the_activity_log_with_old_and_new_values(): void
    {
        $user = User::factory()->withPermissions(PermissionName::SettingsUpdate)->create();

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.admin.settings.update'), [
                'low_stock_threshold' => 12,
                'store_name' => config('app.name'),
            ])
            ->assertOk();

        $activity = Activity::query()->sole();

        $this->assertSame('admin', $activity->log_name);
        $this->assertSame('updated', $activity->event);
        $this->assertTrue($activity->causer?->is($user));
        // The unchanged store name is not recorded as a change.
        $this->assertSame(
            ['old' => ['low_stock_threshold' => 5], 'attributes' => ['low_stock_threshold' => 12]],
            $activity->attribute_changes?->toArray(),
        );
        $this->assertNotNull($activity->properties?->get('request_id'));
    }

    public function test_saving_unchanged_settings_records_nothing(): void
    {
        $user = User::factory()->withPermissions(PermissionName::SettingsUpdate)->create();

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.admin.settings.update'), ['low_stock_threshold' => 5])
            ->assertOk();

        $this->assertSame(0, Activity::query()->count());
    }

    public function test_settings_are_validated(): void
    {
        $user = User::factory()->withPermissions(PermissionName::SettingsUpdate)->create();

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.admin.settings.update'), [
                'default_vat_rate_bp' => 10001,
                'store_email' => 'not-an-email',
                'order_payment_timeout_minutes' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['default_vat_rate_bp', 'store_email', 'order_payment_timeout_minutes']);
    }

    public function test_file_settings_cannot_be_pointed_at_an_arbitrary_url(): void
    {
        $user = User::factory()->withPermissions(PermissionName::SettingsUpdate)->create();

        $this->withToken($this->tokenFor($user))
            ->putJson(route('api.v1.admin.settings.update'), ['logo_url' => 'https://evil.example/logo.png'])
            ->assertOk()
            ->assertJsonPath('data.logo_url', null);
    }

    public function test_uploading_a_new_logo_replaces_the_old_file(): void
    {
        Storage::fake('public');
        $user = User::factory()->withPermissions(PermissionName::SettingsUpdate)->create();
        $token = $this->tokenFor($user);

        $first = $this->withToken($token)
            ->post(route('api.v1.admin.settings.assets.store', 'logo'), [
                'file' => UploadedFile::fake()->image('logo.png', 400, 120),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('data.logo_url');

        $this->assertIsString($first);
        $this->assertCount(1, Storage::disk('public')->files('system'));

        $second = $this->withToken($token)
            ->post(route('api.v1.admin.settings.assets.store', 'logo'), [
                'file' => UploadedFile::fake()->image('logo-2.png', 400, 120),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->json('data.logo_url');

        $this->assertNotSame($first, $second);
        $this->assertCount(1, Storage::disk('public')->files('system'));

        $this->asFreshRequest()
            ->withoutToken()
            ->getJson(route('api.v1.settings.public'))
            ->assertJsonPath('data.logo_url', $second);
    }

    public function test_an_svg_logo_is_refused(): void
    {
        Storage::fake('public');
        $user = User::factory()->withPermissions(PermissionName::SettingsUpdate)->create();

        $svg = UploadedFile::fake()->createWithContent(
            'logo.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        );

        $this->withToken($this->tokenFor($user))
            ->post(route('api.v1.admin.settings.assets.store', 'logo'), ['file' => $svg], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_only_known_store_files_can_be_uploaded(): void
    {
        $user = User::factory()->withPermissions(PermissionName::SettingsUpdate)->create();

        $this->withToken($this->tokenFor($user))
            ->post('/api/v1/admin/settings/assets/store_name', [
                'file' => UploadedFile::fake()->image('x.png'),
            ], ['Accept' => 'application/json'])
            ->assertNotFound();
    }
}
