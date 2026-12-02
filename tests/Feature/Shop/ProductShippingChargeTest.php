<?php

namespace Tests\Feature\Shop;

use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Checkout\QuoteBuilder;
use Database\Seeders\BangladeshLocationSeeder;
use Tests\ApiTestCase;

/**
 * A product's own delivery charge per zone (heavy items): added on top of the
 * zone's normal charge for the rest of the cart, per piece or once, and never
 * waived by "free above".
 */
class ProductShippingChargeTest extends ApiTestCase
{
    protected ShippingZone $inside;

    protected ShippingZone $outside;

    protected Location $dhaka;

    protected Location $sylhet;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(BangladeshLocationSeeder::class);

        $this->dhaka = Location::query()->where('level', 'district')->where('name', 'Dhaka')->sole();
        $this->sylhet = Location::query()->where('level', 'district')->where('name', 'Sylhet')->sole();

        // Inside Dhaka: ৳60, free above ৳5,000.
        $this->inside = ShippingZone::query()->create(['name' => 'Inside Dhaka', 'rate_basis' => 'flat', 'free_above' => 500_000]);
        $this->inside->rates()->create(['range_from' => 0, 'charge' => 6_000]);
        $this->inside->locations()->attach($this->dhaka->id);

        // Everywhere else: ৳120.
        $this->outside = ShippingZone::query()->create(['name' => 'Outside Dhaka', 'rate_basis' => 'flat', 'is_default' => true]);
        $this->outside->rates()->create(['range_from' => 0, 'charge' => 12_000]);
    }

    protected function variant(int $price, int $weight = 0): ProductVariant
    {
        $variant = Product::factory()->create(['category_id' => Category::factory()->create()->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => $price, 'stock' => 100, 'weight_grams' => $weight])->save();

        return $variant->load('product');
    }

    /**
     * A 25 kg rice sack with its own ৳300 charge inside Dhaka only.
     */
    protected function riceSack(bool $perPiece = true): ProductVariant
    {
        $sack = $this->variant(200_000, weight: 25_000);
        $product = $sack->product;
        $this->assertNotNull($product);
        $product->forceFill(['shipping_charge_per_piece' => $perPiece])->save();
        $product->shippingCharges()->create(['shipping_zone_id' => $this->inside->id, 'charge' => 30_000]);

        return $sack->load('product');
    }

    /**
     * @param  list<array{variant: ProductVariant, quantity: int}>  $lines
     * @return array<string, mixed>
     */
    protected function quote(array $lines, ?int $locationId = null, ?int $override = null): array
    {
        return app(QuoteBuilder::class)->build($lines, null, null, $locationId ?? $this->dhaka->id, shippingOverride: $override);
    }

    public function test_a_product_with_its_own_charge_pays_it_per_piece_or_once(): void
    {
        $quote = $this->quote([['variant' => $this->riceSack(), 'quantity' => 2]]);

        $this->assertSame(60_000, $quote['shipping_total'], 'Two sacks at ৳300 each, and no normal charge: nothing else is in the cart.');
        $this->assertSame(0, $quote['shipping']['standard_charge']);
        $this->assertSame(2, $quote['shipping']['product_charges'][0]['quantity']);
        $this->assertSame(60_000, $quote['shipping']['product_charges'][0]['charge']);

        $this->assertSame(30_000, $this->quote([['variant' => $this->riceSack(perPiece: false), 'quantity' => 2]])['shipping_total']);
    }

    public function test_the_rest_of_the_cart_pays_the_normal_charge_on_top(): void
    {
        $shirt = $this->variant(10_000);

        $this->assertSame(6_000, $this->quote([['variant' => $shirt, 'quantity' => 1]])['shipping_total']);

        $quote = $this->quote([
            ['variant' => $shirt, 'quantity' => 1],
            ['variant' => $this->riceSack(), 'quantity' => 1],
        ]);

        $this->assertSame(36_000, $quote['shipping_total']);
        $this->assertSame(6_000, $quote['shipping']['standard_charge']);
    }

    public function test_a_zone_without_the_products_own_charge_uses_its_normal_rate(): void
    {
        $quote = $this->quote([['variant' => $this->riceSack(), 'quantity' => 2]], $this->sylhet->id);

        $this->assertSame(12_000, $quote['shipping_total']);
        $this->assertSame([], $quote['shipping']['product_charges']);
    }

    public function test_free_delivery_waives_only_the_normal_part(): void
    {
        // ৳4,000 of sacks + ৳2,000 of shirts: above the ৳5,000 threshold.
        $quote = $this->quote([
            ['variant' => $this->variant(100_000), 'quantity' => 2],
            ['variant' => $this->riceSack(), 'quantity' => 2],
        ]);

        $this->assertTrue($quote['shipping']['free_applied']);
        $this->assertSame(0, $quote['shipping']['standard_charge']);
        $this->assertSame(60_000, $quote['shipping_total'], 'The sacks still pay their own charge.');
    }

    public function test_by_weight_the_products_own_weight_is_left_out_of_the_bands(): void
    {
        $zone = ShippingZone::query()->create(['name' => 'By weight', 'rate_basis' => 'weight']);
        $zone->rates()->create(['range_from' => 0, 'range_to' => 1000, 'charge' => 6_000]);
        $zone->rates()->create(['range_from' => 1001, 'range_to' => null, 'charge' => 10_000, 'per_extra_kg' => 2_000]);
        $zone->locations()->attach($this->sylhet->id);

        $sack = $this->riceSack();
        $sack->product?->shippingCharges()->create(['shipping_zone_id' => $zone->id, 'charge' => 50_000]);

        $quote = $this->quote([
            ['variant' => $this->variant(10_000, weight: 500), 'quantity' => 1],
            ['variant' => $sack, 'quantity' => 1],
        ], $this->sylhet->id);

        $this->assertSame(56_000, $quote['shipping_total'], 'The 500 g item is in the first band; the 25 kg sack pays only its own ৳500.');
    }

    public function test_a_delivery_charge_agreed_by_staff_replaces_everything(): void
    {
        $quote = $this->quote([['variant' => $this->riceSack(), 'quantity' => 2]], override: 10_000);

        $this->assertSame(10_000, $quote['shipping_total']);
        $this->assertSame([], $quote['shipping']['product_charges']);
    }

    public function test_the_cart_and_buy_now_show_the_products_charge(): void
    {
        $sack = $this->riceSack();

        $this->postJson(route('api.v1.buy-now.quote'), ['variant_id' => $sack->id, 'quantity' => 2, 'district_id' => $this->dhaka->id])
            ->assertOk()
            ->assertJsonPath('data.totals.shipping', 60_000)
            ->assertJsonPath('data.shipping.product_charges.0.product_id', $sack->product_id);
    }

    protected function manager(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ProductsView,
            PermissionName::ProductsCreate,
            PermissionName::ProductsUpdate,
        )->create());
    }

    public function test_staff_set_read_change_and_clear_a_products_charges(): void
    {
        $token = $this->manager();
        $product = Product::factory()->create();

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product->id), [
            'shipping_charges' => [
                ['zone_id' => $this->inside->id, 'charge' => 30_000],
                ['zone_id' => $this->outside->id, 'charge' => 60_000],
            ],
            'shipping_charge_per_piece' => false,
        ])->assertOk();

        $this->withToken($token)->getJson(route('api.v1.admin.products.show', $product->id))
            ->assertOk()
            ->assertJsonPath('data.shipping_charge_per_piece', false)
            ->assertJsonPath('data.shipping_charges', [
                ['zone_id' => $this->inside->id, 'zone_name' => 'Inside Dhaka', 'charge' => 30_000],
                ['zone_id' => $this->outside->id, 'zone_name' => 'Outside Dhaka', 'charge' => 60_000],
            ]);

        // Sending the list again replaces it; leaving it out keeps it.
        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product->id), [
            'shipping_charges' => [['zone_id' => $this->outside->id, 'charge' => 70_000]],
        ])->assertOk();
        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product->id), ['name' => 'Rice sack'])->assertOk();

        $this->assertSame([$this->outside->id => 70_000], $product->shippingCharges()->pluck('charge', 'shipping_zone_id')->all());

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product->id), ['shipping_charges' => []])->assertOk();
        $this->assertSame(0, $product->shippingCharges()->count());
    }

    public function test_a_charge_must_name_a_live_zone_once(): void
    {
        $token = $this->manager();
        $product = Product::factory()->create();
        $gone = ShippingZone::query()->create(['name' => 'Gone', 'rate_basis' => 'flat']);
        $gone->delete();

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product->id), [
            'shipping_charges' => [['zone_id' => $gone->id, 'charge' => 100]],
        ])->assertUnprocessable()->assertJsonValidationErrors('shipping_charges.0.zone_id');

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product->id), [
            'shipping_charges' => [
                ['zone_id' => $this->inside->id, 'charge' => 100],
                ['zone_id' => $this->inside->id, 'charge' => 200],
            ],
        ])->assertUnprocessable();

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product->id), [
            'shipping_charges' => [['zone_id' => $this->inside->id, 'charge' => -1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('shipping_charges.0.charge');
    }

    public function test_a_copy_keeps_the_charges(): void
    {
        $product = $this->riceSack(perPiece: false)->product;
        $this->assertNotNull($product);

        $copy = $this->withToken($this->manager())->postJson(route('api.v1.admin.products.duplicate', $product->id))
            ->assertCreated()
            ->json('data');

        $this->assertFalse($copy['shipping_charge_per_piece']);
        $this->assertSame([$this->inside->id => 30_000], Product::query()->whereKey($copy['id'])->firstOrFail()->shippingCharges()->pluck('charge', 'shipping_zone_id')->all());
    }
}
