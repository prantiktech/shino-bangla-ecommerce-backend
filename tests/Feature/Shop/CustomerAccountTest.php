<?php

namespace Tests\Feature\Shop;

use App\Models\Address;
use App\Models\Location;
use App\Models\Product;
use App\Models\RecentlyViewed;
use App\Models\User;
use Database\Seeders\BangladeshLocationSeeder;
use Tests\ApiTestCase;

class CustomerAccountTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(BangladeshLocationSeeder::class);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function address(array $overrides = []): array
    {
        $district = Location::query()->where('level', 'district')->where('name', 'Dhaka')->sole();

        return $overrides + [
            'label' => 'Home',
            'name' => 'Ada Lovelace',
            'phone' => '01712345678',
            'division_id' => $district->parent_id,
            'district_id' => $district->id,
            'area' => 'Dhanmondi',
            'line1' => 'House 12, Road 5',
        ];
    }

    public function test_the_first_address_saved_becomes_the_default_and_the_number_is_normalised(): void
    {
        $customer = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.addresses.store'), $this->address())
            ->assertCreated()
            ->assertJsonPath('data.phone', '+8801712345678')
            ->assertJsonPath('data.is_default_shipping', true)
            ->assertJsonPath('data.district.name', 'Dhaka');
    }

    public function test_setting_a_new_default_clears_the_old_one(): void
    {
        $customer = User::factory()->customer()->create();
        $token = $this->tokenFor($customer);

        $first = $this->withToken($token)->postJson(route('api.v1.me.addresses.store'), $this->address())->json('data.id');
        $second = $this->withToken($token)
            ->postJson(route('api.v1.me.addresses.store'), $this->address(['label' => 'Office', 'is_default_shipping' => true]))
            ->assertCreated()
            ->json('data.id');

        $this->assertFalse(Address::query()->where('id', $first)->sole()->is_default_shipping);
        $this->assertTrue(Address::query()->where('id', $second)->sole()->is_default_shipping);

        // The default is listed first.
        $this->withToken($token)->getJson(route('api.v1.me.addresses.index'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $second);
    }

    public function test_an_address_is_edited_and_deleted(): void
    {
        $customer = User::factory()->customer()->create();
        $token = $this->tokenFor($customer);
        $id = $this->withToken($token)->postJson(route('api.v1.me.addresses.store'), $this->address())->json('data.id');

        $this->withToken($token)->putJson(route('api.v1.me.addresses.update', $id), ['line1' => 'House 99'])
            ->assertOk()
            ->assertJsonPath('data.line1', 'House 99');

        $this->withToken($token)->deleteJson(route('api.v1.me.addresses.destroy', $id))->assertNoContent();
        $this->assertSoftDeleted('addresses', ['id' => $id]);
        $this->withToken($token)->getJson(route('api.v1.me.addresses.index'))->assertJsonPath('data', []);
    }

    public function test_one_customer_cannot_see_or_touch_another_ones_addresses(): void
    {
        $ada = User::factory()->customer()->create();
        $eve = User::factory()->customer()->create();
        $id = $this->withToken($this->tokenFor($ada))->postJson(route('api.v1.me.addresses.store'), $this->address())->json('data.id');

        $this->asFreshRequest()
            ->withToken($this->tokenFor($eve))
            ->putJson(route('api.v1.me.addresses.update', $id), ['line1' => 'Somewhere else'])
            ->assertNotFound();

        $this->withToken($this->tokenFor($eve))->getJson(route('api.v1.me.addresses.index'))->assertJsonPath('data', []);
    }

    public function test_an_address_needs_a_valid_district_and_phone(): void
    {
        $customer = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.addresses.store'), $this->address([
                'phone' => 'not-a-number',
                'district_id' => Location::query()->where('level', 'division')->value('id'),
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'district_id']);
    }

    public function test_products_are_saved_to_and_removed_from_the_wishlist(): void
    {
        $customer = User::factory()->customer()->create();
        $token = $this->tokenFor($customer);
        $product = Product::factory()->create();
        $hidden = Product::factory()->hidden()->create();

        $this->withToken($token)->postJson(route('api.v1.me.wishlist.store'), ['product_id' => $product->id])->assertCreated();
        // Saving the same product twice is harmless.
        $this->withToken($token)->postJson(route('api.v1.me.wishlist.store'), ['product_id' => $product->id])->assertCreated();
        $this->withToken($token)->postJson(route('api.v1.me.wishlist.store'), ['product_id' => $hidden->id])->assertCreated();

        // A product taken off sale is not listed.
        $this->withToken($token)->getJson(route('api.v1.me.wishlist.index'))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$product->id]);

        $this->withToken($token)->deleteJson(route('api.v1.me.wishlist.destroy', $product))->assertNoContent();
        $this->withToken($token)->getJson(route('api.v1.me.wishlist.index'))->assertJsonPath('data', []);
    }

    public function test_recently_viewed_keeps_the_newest_and_moves_repeats_to_the_front(): void
    {
        $customer = User::factory()->customer()->create();
        $token = $this->tokenFor($customer);
        /** @var list<Product> $products */
        $products = Product::factory()->count(3)->create()->all();

        foreach ($products as $product) {
            $this->withToken($token)->postJson(route('api.v1.me.recently-viewed.store'), ['product_id' => $product->id])->assertNoContent();
            $this->travel(1)->minutes();
        }

        $this->withToken($token)->postJson(route('api.v1.me.recently-viewed.store'), ['product_id' => $products[0]->id])->assertNoContent();

        $this->withToken($token)->getJson(route('api.v1.me.recently-viewed.index'))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$products[0]->id, $products[2]->id, $products[1]->id]);

        $this->assertSame(3, RecentlyViewed::query()->count());
    }

    public function test_the_wishlist_and_addresses_require_signing_in(): void
    {
        $this->getJson(route('api.v1.me.wishlist.index'))->assertUnauthorized();
        $this->getJson(route('api.v1.me.addresses.index'))->assertUnauthorized();
        $this->getJson(route('api.v1.me.recently-viewed.index'))->assertUnauthorized();
    }
}
