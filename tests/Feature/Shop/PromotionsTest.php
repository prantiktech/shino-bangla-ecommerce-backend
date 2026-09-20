<?php

namespace Tests\Feature\Shop;

use App\Enums\PermissionName;
use App\Exceptions\CouponExpiredException;
use App\Exceptions\CouponUsageExceededException;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Discounts\CouponValidator;
use Tests\ApiTestCase;

class PromotionsTest extends ApiTestCase
{
    protected function marketer(PermissionName ...$extra): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::DiscountsView,
            PermissionName::DiscountsCreate,
            PermissionName::DiscountsUpdate,
            PermissionName::DiscountsDelete,
            ...$extra,
        )->create());
    }

    protected function variant(int $price = 100_000): ProductVariant
    {
        $variant = Product::factory()->create()->variants()->firstOrFail();
        $variant->forceFill(['price' => $price, 'stock' => 50])->save();

        return $variant;
    }

    public function test_a_coupon_only_works_between_its_dates(): void
    {
        $coupon = Coupon::query()->create([
            'code' => 'EID', 'type' => 'percent', 'value' => 1000,
            'starts_at' => now()->addDay(), 'expires_at' => now()->addWeek(),
        ]);

        $started = true;

        try {
            app(CouponValidator::class)->validate('EID', 100_000);
        } catch (CouponExpiredException) {
            $started = false;
        }

        $this->assertFalse($started, 'A coupon that has not started must be refused.');

        $this->travelTo(now()->addDays(2));
        $this->assertSame($coupon->id, app(CouponValidator::class)->validate('EID', 100_000)->id);

        $this->travelTo(now()->addMonth());
        $this->expectException(CouponExpiredException::class);
        app(CouponValidator::class)->validate('EID', 100_000);
    }

    public function test_the_total_usage_limit_is_enforced(): void
    {
        $coupon = Coupon::query()->create(['code' => 'FIRST50', 'type' => 'fixed', 'value' => 5_000, 'usage_limit' => 2]);
        $coupon->forceFill(['used_count' => 2])->save();

        $this->expectException(CouponUsageExceededException::class);
        app(CouponValidator::class)->validate('FIRST50', 100_000);
    }

    public function test_one_per_customer_counts_the_account_and_the_phone_number_together(): void
    {
        $coupon = Coupon::query()->create(['code' => 'ONCE', 'type' => 'fixed', 'value' => 5_000, 'per_user_limit' => 1]);
        $customer = User::factory()->customer()->withPhone('+8801712345678')->create();

        // Used once as a guest, with the same number the account carries.
        CouponRedemption::query()->create(['coupon_id' => $coupon->id, 'phone' => '+8801712345678', 'amount' => 5_000]);

        $this->expectException(CouponUsageExceededException::class);
        app(CouponValidator::class)->validate('ONCE', 100_000, $customer);
    }

    public function test_a_flash_sale_prices_a_variant_only_while_it_runs(): void
    {
        $variant = $this->variant(100_000);
        $sale = FlashSale::query()->create([
            'title' => 'Eid sale',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addDay(),
        ]);
        $sale->items()->create(['product_variant_id' => $variant->id, 'sale_price' => 70_000]);
        $slug = $variant->product?->slug;

        $this->getJson(route('api.v1.catalog.products.show', $slug))
            ->assertJsonPath('data.variants.0.price', 100_000)
            ->assertJsonPath('data.variants.0.compare_at', null);

        $this->travelTo(now()->addHours(2));

        $this->getJson(route('api.v1.catalog.products.show', $slug))
            ->assertJsonPath('data.variants.0.price', 70_000)
            ->assertJsonPath('data.variants.0.compare_at', 100_000)
            ->assertJsonPath('data.variants.0.discount_percent', 30);

        $this->travelTo(now()->addDays(2));

        $this->getJson(route('api.v1.catalog.products.show', $slug))
            ->assertJsonPath('data.variants.0.price', 100_000);
    }

    public function test_a_flash_sale_price_is_used_in_the_cart_too(): void
    {
        $variant = $this->variant(100_000);
        $sale = FlashSale::query()->create(['title' => 'Now', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);
        $sale->items()->create(['product_variant_id' => $variant->id, 'sale_price' => 60_000]);

        $this->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => 2])
            ->assertCreated()
            ->assertJsonPath('data.items.0.unit_price', 60_000)
            ->assertJsonPath('data.totals.subtotal', 120_000);
    }

    public function test_a_sale_price_above_the_shelf_price_is_ignored(): void
    {
        $variant = $this->variant(100_000);
        $sale = FlashSale::query()->create(['title' => 'Bad', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addDay()]);
        $sale->items()->create(['product_variant_id' => $variant->id, 'sale_price' => 150_000]);

        $this->getJson(route('api.v1.catalog.products.show', $variant->product?->slug))
            ->assertJsonPath('data.variants.0.price', 100_000);
    }

    public function test_the_back_office_manages_coupons(): void
    {
        $token = $this->marketer();

        $id = $this->withToken($token)
            ->postJson(route('api.v1.admin.coupons.store'), [
                'code' => 'WELCOME', 'type' => 'percent', 'value' => 1500, 'max_discount' => 50_000, 'per_user_limit' => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.summary', '15% off')
            ->json('data.id');

        $this->withToken($token)->postJson(route('api.v1.admin.coupons.store'), ['code' => 'welcome', 'type' => 'fixed', 'value' => 100])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        $this->withToken($token)->postJson(route('api.v1.admin.coupons.store'), ['code' => 'TOOMUCH', 'type' => 'percent', 'value' => 12000])
            ->assertJsonValidationErrors(['value']);

        $this->withToken($token)->putJson(route('api.v1.admin.coupons.update', $id), ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $this->withToken($token)->deleteJson(route('api.v1.admin.coupons.destroy', $id))->assertNoContent();
        $this->assertSoftDeleted('coupons', ['id' => $id]);
    }

    public function test_the_back_office_manages_flash_sales(): void
    {
        $variant = $this->variant();
        $token = $this->marketer();

        $id = $this->withToken($token)
            ->postJson(route('api.v1.admin.flash-sales.store'), [
                'title' => 'Winter sale',
                'starts_at' => now()->subMinute()->toAtomString(),
                'ends_at' => now()->addDay()->toAtomString(),
                'items' => [['variant_id' => $variant->id, 'sale_price' => 50_000]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.is_running', true)
            ->assertJsonPath('data.items.0.sale_price', 50_000)
            ->json('data.id');

        $this->getJson(route('api.v1.catalog.products.show', $variant->product?->slug))
            ->assertJsonPath('data.variants.0.price', 50_000);

        $this->withToken($token)->putJson(route('api.v1.admin.flash-sales.update', $id), [
            'items' => [['variant_id' => $variant->id, 'sale_price' => 40_000]],
        ])->assertOk();

        $this->getJson(route('api.v1.catalog.products.show', $variant->product?->slug))
            // A changed sale price must show at once.
            ->assertJsonPath('data.variants.0.price', 40_000);

        $this->withToken($token)->deleteJson(route('api.v1.admin.flash-sales.destroy', $id))->assertNoContent();

        $this->getJson(route('api.v1.catalog.products.show', $variant->product?->slug))
            ->assertJsonPath('data.variants.0.price', 100_000);
    }

    public function test_the_back_office_manages_delivery_zones(): void
    {
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::ShippingView, PermissionName::ShippingUpdate)->create());

        $id = $this->withToken($token)
            ->postJson(route('api.v1.admin.shipping-zones.store'), [
                'name' => 'Inside Dhaka',
                'type' => 'inside_city',
                'rate_basis' => 'flat',
                'is_default' => true,
                'delivery_days_min' => 1,
                'delivery_days_max' => 2,
                'rates' => [['range_from' => 0, 'charge' => 6_000]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.rates.0.charge', 6_000)
            ->json('data.id');

        $this->withToken($token)->putJson(route('api.v1.admin.shipping-zones.update', $id), [
            'rates' => [['range_from' => 0, 'range_to' => 1000, 'charge' => 8_000], ['range_from' => 1001, 'charge' => 12_000]],
        ])->assertOk()->assertJsonCount(2, 'data.rates');

        $this->getJson(route('api.v1.catalog.shipping.zones'))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Inside Dhaka')
            ->assertJsonPath('data.0.rates.0.charge', 8_000);

        $this->assertSame(1, ShippingZone::query()->where('is_default', true)->count());
    }

    public function test_promotions_need_their_permissions(): void
    {
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::ProductsView)->create());

        $this->withToken($token)->getJson(route('api.v1.admin.coupons.index'))->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.flash-sales.index'))->assertForbidden();
        $this->withToken($token)->getJson(route('api.v1.admin.shipping-zones.index'))->assertForbidden();
    }
}
