<?php

namespace Tests\Feature\Shop;

use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Services\Checkout\QuoteBuilder;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\BangladeshLocationSeeder;
use Tests\ApiTestCase;

/**
 * The totals engine: what an order comes to, and that its parts add up.
 */
class QuoteTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Districts are what delivery zones are keyed on.
        $this->seed(BangladeshLocationSeeder::class);
    }

    protected function variant(int $price, ?int $vatRate = null, int $weight = 0): ProductVariant
    {
        $category = Category::factory()->create(['vat_rate_bp' => $vatRate]);
        $variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => $price, 'stock' => 100, 'weight_grams' => $weight])->save();

        $variant->load('product');

        return $variant;
    }

    /**
     * @param  list<array{variant: ProductVariant, quantity: int}>  $lines
     * @return array<string, mixed>
     */
    protected function quote(array $lines, ?string $coupon = null, ?int $locationId = null): array
    {
        return app(QuoteBuilder::class)->build($lines, null, $coupon, $locationId);
    }

    public function test_vat_is_added_on_top_at_each_products_own_rate(): void
    {
        $fifteen = $this->variant(100_000, vatRate: 1500);
        $exempt = $this->variant(50_000, vatRate: 0);

        $quote = $this->quote([
            ['variant' => $fifteen, 'quantity' => 2],
            ['variant' => $exempt, 'quantity' => 1],
        ]);

        $this->assertSame(250_000, $quote['subtotal']);
        $this->assertSame(30_000, $quote['vat_total'], '15% of 200,000 and nothing on the exempt line.');
        $this->assertSame(280_000, $quote['grand_total']);
    }

    public function test_a_discount_is_split_across_the_lines_so_the_parts_add_up(): void
    {
        Coupon::query()->create(['code' => 'THIRD', 'type' => 'percent', 'value' => 3333]);

        $a = $this->variant(1_000, vatRate: 1500);
        $b = $this->variant(1_000, vatRate: 1500);
        $c = $this->variant(1_000, vatRate: 1500);

        $quote = $this->quote([
            ['variant' => $a, 'quantity' => 1],
            ['variant' => $b, 'quantity' => 1],
            ['variant' => $c, 'quantity' => 1],
        ], 'THIRD');

        $this->assertSame(1_000, $quote['discount_total']);
        $this->assertSame(1_000, array_sum(array_column($quote['items'], 'discount')), 'The split must equal the discount exactly.');
        $this->assertSame([334, 333, 333], array_column($quote['items'], 'discount'));

        // VAT is charged on what is left after the discount.
        $this->assertSame(300, $quote['vat_total']);
        $this->assertSame(2_300, $quote['grand_total']);
        $this->assertSame($quote['grand_total'], array_sum(array_column($quote['items'], 'line_total')));
    }

    public function test_a_percentage_coupon_is_capped_and_a_fixed_one_never_exceeds_the_order(): void
    {
        Coupon::query()->create(['code' => 'CAPPED', 'type' => 'percent', 'value' => 5000, 'max_discount' => 10_000]);
        Coupon::query()->create(['code' => 'HUGE', 'type' => 'fixed', 'value' => 500_000]);
        $variant = $this->variant(100_000);

        $this->assertSame(10_000, $this->quote([['variant' => $variant, 'quantity' => 1]], 'CAPPED')['discount_total']);
        $this->assertSame(100_000, $this->quote([['variant' => $variant, 'quantity' => 1]], 'HUGE')['discount_total']);
    }

    public function test_delivery_is_charged_by_the_zone_covering_the_address(): void
    {
        $dhaka = Location::query()->where('level', 'district')->where('name', 'Dhaka')->sole();
        $sylhet = Location::query()->where('level', 'district')->where('name', 'Sylhet')->sole();

        $inside = ShippingZone::query()->create(['name' => 'Inside Dhaka', 'type' => 'inside_city', 'rate_basis' => 'flat', 'delivery_days_min' => 1, 'delivery_days_max' => 2]);
        $inside->rates()->create(['range_from' => 0, 'charge' => 6_000]);
        $inside->locations()->attach($dhaka->id);

        $outside = ShippingZone::query()->create(['name' => 'Outside Dhaka', 'type' => 'outside_city', 'rate_basis' => 'flat', 'is_default' => true]);
        $outside->rates()->create(['range_from' => 0, 'charge' => 12_000]);

        $variant = $this->variant(50_000);
        $lines = [['variant' => $variant, 'quantity' => 1]];

        $this->assertSame(6_000, $this->quote($lines, locationId: $dhaka->id)['shipping_total']);
        $this->assertSame(1, $this->quote($lines, locationId: $dhaka->id)['shipping']['delivery_days_min']);
        $this->assertSame(12_000, $this->quote($lines, locationId: $sylhet->id)['shipping_total'], 'Anywhere uncovered falls to the default zone.');
    }

    public function test_delivery_by_weight_adds_a_charge_per_extra_kilo(): void
    {
        $zone = ShippingZone::query()->create(['name' => 'By weight', 'rate_basis' => 'weight', 'is_default' => true]);
        $zone->rates()->create(['range_from' => 0, 'range_to' => 1000, 'charge' => 6_000]);
        $zone->rates()->create(['range_from' => 1001, 'range_to' => null, 'charge' => 10_000, 'per_extra_kg' => 2_000]);

        $light = $this->variant(10_000, weight: 500);
        $heavy = $this->variant(10_000, weight: 1200);

        $this->assertSame(6_000, $this->quote([['variant' => $light, 'quantity' => 1]])['shipping_total']);
        // 3.6 kg: the 1 kg+ band plus three more started kilos.
        $this->assertSame(16_000, $this->quote([['variant' => $heavy, 'quantity' => 3]])['shipping_total']);
    }

    public function test_delivery_is_free_above_a_threshold(): void
    {
        $zone = ShippingZone::query()->create(['name' => 'Free over 5000', 'rate_basis' => 'flat', 'is_default' => true, 'free_above' => 500_000]);
        $zone->rates()->create(['range_from' => 0, 'charge' => 6_000]);
        $variant = $this->variant(100_000);

        $this->assertSame(6_000, $this->quote([['variant' => $variant, 'quantity' => 4]])['shipping_total']);

        $quote = $this->quote([['variant' => $variant, 'quantity' => 5]]);
        $this->assertSame(0, $quote['shipping_total']);
        $this->assertTrue($quote['shipping']['free_applied']);
    }

    public function test_vat_can_be_charged_on_delivery_too(): void
    {
        app(SettingsRepository::class)->update([
            SettingKey::VatOnShipping->value => true,
            SettingKey::DefaultVatRate->value => 1500,
        ]);

        $zone = ShippingZone::query()->create(['name' => 'Flat', 'rate_basis' => 'flat', 'is_default' => true]);
        $zone->rates()->create(['range_from' => 0, 'charge' => 10_000]);

        $quote = $this->quote([['variant' => $this->variant(100_000, vatRate: 1500), 'quantity' => 1]]);

        $this->assertSame(1_500, $quote['shipping_vat']);
        $this->assertSame(16_500, $quote['vat_total'], 'VAT on the goods plus VAT on the delivery.');
        $this->assertSame(126_500, $quote['grand_total']);
    }

    public function test_a_coupon_that_no_longer_applies_stops_checkout_but_not_the_cart(): void
    {
        Coupon::query()->create(['code' => 'MIN', 'type' => 'fixed', 'value' => 1_000, 'min_purchase' => 500_000]);
        $lines = [['variant' => $this->variant(10_000), 'quantity' => 1]];

        $lenient = app(QuoteBuilder::class)->build($lines, null, 'MIN');
        $this->assertSame(0, $lenient['discount_total']);
        $this->assertNotNull($lenient['coupon_error']);

        $this->expectException(\App\Exceptions\CouponMinimumNotMetException::class);
        app(QuoteBuilder::class)->build($lines, null, 'MIN', strictCoupon: true);
    }
}
