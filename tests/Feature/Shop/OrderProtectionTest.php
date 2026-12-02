<?php

namespace Tests\Feature\Shop;

use App\Enums\ContactRuleKind;
use App\Enums\ContactRuleType;
use App\Enums\OrderStatus;
use App\Enums\OtpPurpose;
use App\Enums\PermissionName;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\ContactRule;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\User;
use App\Notifications\OneTimeCodeNotification;
use App\Services\Fraud\FraudCheckManager;
use App\Services\Fraud\FraudCheckProvider;
use App\Services\Orders\OrderStatusService;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * The fake-order protection under Order settings: blocked and trusted
 * numbers, the duplicate-order window, courier protection on the shop's own
 * history, mobile verification - and the Fraud check tab staff look at.
 */
class OrderProtectionTest extends ApiTestCase
{
    protected const string PHONE = '+8801712345678';

    protected ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->seed(BangladeshLocationSeeder::class);

        // These tests place many orders from one address in a minute.
        config(['security.rate_limits.guest_order' => 1000]);

        $zone = ShippingZone::query()->create([
            'name' => 'Inside Dhaka', 'type' => 'inside_city', 'rate_basis' => 'flat',
            'is_default' => true, 'delivery_days_min' => 1, 'delivery_days_max' => 2,
        ]);
        $zone->rates()->create(['range_from' => 0, 'charge' => 6_000]);

        $category = Category::factory()->create(['vat_rate_bp' => 0]);
        $this->variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $this->variant->forceFill(['price' => 100_000, 'stock' => 1000])->save();
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    protected function settings(array $settings): void
    {
        app(SettingsRepository::class)->update($settings);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function buyNow(array $extra = []): array
    {
        return $extra + [
            'variant_id' => $this->variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => [
                'name' => 'Rafi Ahmed',
                'phone' => '01712345678',
                'line1' => 'House 12, Road 4',
                'district_id' => Location::query()->where('level', 'district')->where('name', 'Dhaka')->value('id'),
            ],
            'payment_method' => 'cod',
        ];
    }

    /**
     * Earlier orders from the number that ended as given.
     */
    protected function history(OrderStatus ...$endings): void
    {
        $statuses = app(OrderStatusService::class);

        foreach ($endings as $ending) {
            $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();
            $order = Order::query()->latest('id')->firstOrFail();
            $order->forceFill(['placed_at' => now()->subDays(30)])->save();

            $path = match ($ending) {
                OrderStatus::Delivered => [OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Packed, OrderStatus::Shipped, OrderStatus::Delivered],
                OrderStatus::Returned => [OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Packed, OrderStatus::Shipped, OrderStatus::Returned],
                default => [OrderStatus::Cancelled],
            };

            foreach ($path as $step) {
                $statuses->transition($order, $step);
            }
        }
    }

    protected function staff(PermissionName ...$permissions): string
    {
        return $this->tokenFor(User::factory()->withPermissions(...$permissions)->create());
    }

    public function test_the_order_records_where_it_came_from(): void
    {
        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow(['customer_ip' => '103.92.84.10']))->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame('127.0.0.1', $order->ip_address);
        $this->assertSame('103.92.84.10', $order->customer_ip);

        $this->withToken($this->staff(PermissionName::OrdersView))
            ->getJson(route('api.v1.admin.orders.show', $order))
            ->assertJsonPath('data.ip_address', '127.0.0.1')
            ->assertJsonPath('data.customer_ip', '103.92.84.10');

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow(['customer_ip' => 'not-an-ip']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('customer_ip');
    }

    public function test_a_second_order_inside_the_window_is_refused(): void
    {
        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();

        // Off by default.
        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();

        $this->settings([SettingKey::DuplicateOrderBlock->value => true, SettingKey::DuplicateOrderMinutes->value => 15]);

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow(['phone' => '+880 1712-345678']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'DUPLICATE_ORDER')
            ->assertJsonPath('message', 'You placed an order with this number a few minutes ago. Please wait 15 more minutes before ordering again, or contact us.');

        $this->assertSame(1, Activity::query()->where('event', 'order_refused')->where('log_name', 'security')->count());

        $this->travel(16)->minutes();

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();
    }

    public function test_a_cancelled_order_does_not_count_as_a_duplicate(): void
    {
        $this->settings([SettingKey::DuplicateOrderBlock->value => true]);

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();
        app(OrderStatusService::class)->transition(Order::query()->sole(), OrderStatus::Cancelled);

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();
    }

    public function test_courier_protection_judges_only_with_enough_finished_parcels(): void
    {
        $this->settings([
            SettingKey::CourierProtection->value => true,
            SettingKey::CourierMinSuccessRate->value => 50,
            SettingKey::CourierMinParcels->value => 3,
        ]);

        // One refused parcel, and a cancelled order that was never refused.
        $this->history(OrderStatus::Returned, OrderStatus::Cancelled);
        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();
        Order::query()->latest('id')->firstOrFail()->forceFill(['placed_at' => now()->subDays(30)])->save();

        // Three finished: one delivered, two refused - 33%, below 50%.
        $this->history(OrderStatus::Returned, OrderStatus::Delivered);

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertForbidden()
            ->assertJsonPath('code', 'DELIVERY_RISK_TOO_HIGH');

        // Staff vouch for the customer: let through.
        ContactRule::query()->forceCreate(['type' => ContactRuleType::Phone, 'value' => self::PHONE, 'rule' => ContactRuleKind::Trusted]);

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();
    }

    public function test_a_blocked_number_or_address_cannot_order_at_all(): void
    {
        $token = $this->staff(PermissionName::FraudView, PermissionName::FraudUpdate);

        $this->withToken($token)->postJson(route('api.v1.admin.contact-rules.store'), [
            'type' => 'phone', 'value' => '01712345678', 'rule' => 'blocked', 'reason' => 'Fake orders',
        ])->assertCreated()->assertJsonPath('data.value', self::PHONE);

        $this->asFreshRequest()->withoutToken()
            ->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertForbidden()
            ->assertJsonPath('code', 'CUSTOMER_BLOCKED');

        $this->withToken($token)->postJson(route('api.v1.admin.contact-rules.store'), [
            'type' => 'ip', 'value' => '103.92.84.10', 'rule' => 'blocked',
        ])->assertCreated();

        $this->asFreshRequest()->withoutToken()
            ->postJson(route('api.v1.buy-now.store'), $this->buyNow(['phone' => '01812345678', 'customer_ip' => '103.92.84.10']))
            ->assertForbidden()
            ->assertJsonPath('code', 'CUSTOMER_BLOCKED');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_blocking_a_customer_also_refuses_guest_orders_from_their_number(): void
    {
        $customer = User::factory()->customer()->withPhone(self::PHONE)->create();
        $token = $this->staff(PermissionName::CustomersUpdate);

        $this->withToken($token)
            ->putJson(route('api.v1.admin.customers.update', $customer->id), ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->asFreshRequest()->withoutToken()
            ->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertForbidden()
            ->assertJsonPath('code', 'CUSTOMER_BLOCKED');

        // A number staff had vouched for does not outweigh the blocked account.
        ContactRule::query()->forceCreate(['type' => ContactRuleType::Phone, 'value' => self::PHONE, 'rule' => ContactRuleKind::Trusted]);

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertForbidden()
            ->assertJsonPath('code', 'CUSTOMER_BLOCKED');

        $this->assertSame(2, Activity::query()->where('event', 'order_refused')->count());

        // Anyone else still orders.
        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow(['phone' => '01812345678']))->assertCreated();

        // Unblocking lets the number order again, and leaves staff's own rule alone.
        $this->withToken($token)
            ->putJson(route('api.v1.admin.customers.update', $customer->id), ['is_active' => true])
            ->assertOk();

        $this->asFreshRequest()->withoutToken()
            ->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertCreated();

        $this->assertSame(1, ContactRule::query()->count());
    }

    public function test_a_number_from_a_blocked_customers_own_orders_is_refused_too(): void
    {
        // Signed up by email, so the account itself has no mobile number.
        $customer = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertCreated();

        $customer->forceFill(['is_active' => false])->save();

        $this->asFreshRequest()->withoutToken()
            ->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertForbidden()
            ->assertJsonPath('code', 'CUSTOMER_BLOCKED');

        $this->assertSame(1, Order::query()->count());
    }

    public function test_a_deactivated_staff_members_number_is_not_blocked(): void
    {
        User::factory()->withPermissions(PermissionName::OrdersView)->withPhone(self::PHONE)->inactive()->create();

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())->assertCreated();
    }

    public function test_staff_manage_blocked_and_trusted_numbers(): void
    {
        $token = $this->staff(PermissionName::FraudView, PermissionName::FraudUpdate);

        $id = $this->withToken($token)->postJson(route('api.v1.admin.contact-rules.store'), [
            'type' => 'phone', 'value' => '01712345678', 'rule' => 'blocked',
        ])->assertCreated()->json('data.id');

        // Setting another rule on the same number replaces the first.
        $this->withToken($token)->postJson(route('api.v1.admin.contact-rules.store'), [
            'type' => 'phone', 'value' => '+8801712345678', 'rule' => 'trusted', 'reason' => 'Called, genuine buyer',
        ])->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.rule', 'trusted');

        // An address can only be blocked.
        $this->withToken($token)->postJson(route('api.v1.admin.contact-rules.store'), [
            'type' => 'ip', 'value' => '103.92.84.10', 'rule' => 'trusted',
        ])->assertUnprocessable()->assertJsonValidationErrors('rule');

        $this->withToken($token)->getJson(route('api.v1.admin.contact-rules.index', ['rule' => 'trusted']))
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->withToken($token)->deleteJson(route('api.v1.admin.contact-rules.destroy', $id))->assertNoContent();
        $this->assertSoftDeleted('contact_rules', ['id' => $id]);

        $this->assertSame(3, Activity::query()->whereIn('event', ['contact_blocked', 'contact_trusted', 'contact_rule_removed'])->count());

        $viewer = $this->staff(PermissionName::FraudView);
        $this->asFreshRequest()->withToken($viewer)->postJson(route('api.v1.admin.contact-rules.store'), [
            'type' => 'phone', 'value' => '01712345678', 'rule' => 'blocked',
        ])->assertForbidden();
    }

    public function test_sms_switches_cannot_be_turned_on_without_an_sms_provider(): void
    {
        $owner = $this->staff(PermissionName::SettingsView, PermissionName::SettingsUpdate);
        config(['security.otp.master_code' => null]);

        $this->withToken($owner)
            ->putJson(route('api.v1.admin.settings.update'), ['order_phone_verification' => true, 'order_confirmation_sms' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['order_phone_verification', 'order_confirmation_sms']);

        // The master code is enough to try verification on a staging server...
        config(['security.otp.master_code' => '123456']);

        $this->withToken($owner)
            ->putJson(route('api.v1.admin.settings.update'), ['order_phone_verification' => true])
            ->assertOk();

        // ...but only a real provider sends confirmations.
        $this->withToken($owner)
            ->putJson(route('api.v1.admin.settings.update'), ['order_confirmation_sms' => true])
            ->assertUnprocessable();

        config(['sms.driver' => 'ssl_wireless']);

        $this->withToken($owner)
            ->putJson(route('api.v1.admin.settings.update'), ['order_confirmation_sms' => true, 'duplicate_order_block' => true, 'courier_min_parcels' => 3])
            ->assertOk()
            ->assertJsonPath('data.order_confirmation_sms', true);
    }

    public function test_mobile_verification_asks_for_the_code_sent_to_the_number(): void
    {
        $this->settings([SettingKey::OrderPhoneVerification->value => true]);

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PHONE_VERIFICATION_REQUIRED');

        $this->postJson(route('api.v1.orders.phone-code'), ['phone' => '01712345678'])
            ->assertAccepted()
            ->assertJsonPath('data.required', true);

        $code = null;
        Notification::assertSentOnDemand(OneTimeCodeNotification::class, function (OneTimeCodeNotification $notification) use (&$code): bool {
            $code = $notification->code;

            return $notification->purpose === OtpPurpose::OrderVerification;
        });
        $this->assertIsString($code);

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow(['phone_code' => $code === '000000' ? '111111' : '000000']))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'OTP_INVALID');

        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow(['phone_code' => $code]))->assertCreated();
    }

    public function test_a_customer_ordering_to_their_own_verified_number_needs_no_code(): void
    {
        $this->settings([SettingKey::OrderPhoneVerification->value => true]);
        $customer = User::factory()->customer()->withPhone(self::PHONE)->create(['phone_verified_at' => now()]);

        $this->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.buy-now.store'), $this->buyNow())
            ->assertCreated();

        // Without verification switched on, nothing is sent.
        $this->settings([SettingKey::OrderPhoneVerification->value => false]);

        $this->postJson(route('api.v1.orders.phone-code'), ['phone' => '01712345678'])
            ->assertOk()
            ->assertJsonPath('data.required', false);
    }

    public function test_the_fraud_check_tab_shows_the_shops_history_and_asks_the_provider_on_demand(): void
    {
        $this->history(OrderStatus::Delivered, OrderStatus::Delivered, OrderStatus::Returned, OrderStatus::Cancelled);
        $this->postJson(route('api.v1.buy-now.store'), $this->buyNow(['customer_ip' => '103.92.84.10']))->assertCreated();
        $order = Order::query()->latest('id')->firstOrFail();

        $token = $this->staff(PermissionName::FraudView);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.orders.fraud-check.show', $order))
            ->assertOk()
            ->assertJsonPath('data.phone', self::PHONE)
            ->assertJsonPath('data.shop', [
                'orders' => 5, 'delivered' => 2, 'returned' => 1, 'cancelled' => 1,
                'in_progress' => 1, 'finished' => 3, 'success_rate' => 66,
            ])
            ->assertJsonPath('data.checkout.would_block', false)
            ->assertJsonPath('data.provider', ['connected' => false, 'checked' => false])
            ->assertJsonPath('data.order.customer_ip', '103.92.84.10');

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.fraud-check.provider', $order))
            ->assertStatus(503)
            ->assertJsonPath('code', 'FRAUD_CHECK_UNAVAILABLE');

        // Once a provider is connected, the same button returns its figures.
        app(FraudCheckManager::class)->extend('demo', fn (): FraudCheckProvider => new class implements FraudCheckProvider
        {
            public function name(): string
            {
                return 'Demo checker';
            }

            public function check(string $phone): array
            {
                return ['total' => 12, 'delivered' => 9, 'returned' => 3, 'success_rate' => 75, 'couriers' => [
                    ['name' => 'Steadfast', 'total' => 8, 'delivered' => 6, 'returned' => 2],
                    ['name' => 'Pathao', 'total' => 4, 'delivered' => 3, 'returned' => 1],
                ]];
            }
        });
        config(['fraud.driver' => 'demo']);

        $this->withToken($token)
            ->postJson(route('api.v1.admin.orders.fraud-check.provider', $order))
            ->assertOk()
            ->assertJsonPath('data.provider.name', 'Demo checker')
            ->assertJsonPath('data.provider.success_rate', 75)
            ->assertJsonPath('data.provider.couriers.1.name', 'Pathao')
            ->assertJsonPath('data.shop.success_rate', 66);

        $this->withToken($token)
            ->getJson(route('api.v1.admin.fraud-check.lookup', ['phone' => '01712345678']))
            ->assertOk()
            ->assertJsonPath('data.shop.orders', 5)
            ->assertJsonPath('data.provider.checked', false);

        $this->assertSame(1, Activity::query()->where('event', 'fraud_checked')->count());

        $this->asFreshRequest()->withToken($this->staff(PermissionName::OrdersView))
            ->getJson(route('api.v1.admin.orders.fraud-check.show', $order))
            ->assertForbidden();
    }
}
