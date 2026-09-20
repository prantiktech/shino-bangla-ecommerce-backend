<?php

namespace Tests\Feature\Shop;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Cart\CartResolver;
use Tests\ApiTestCase;

class CartTest extends ApiTestCase
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function variant(int $stock = 50, int $price = 10_000, array $attributes = []): ProductVariant
    {
        $variant = Product::factory()->create()->variants()->firstOrFail();
        $variant->forceFill($attributes + ['stock' => $stock, 'price' => $price])->save();

        return $variant;
    }

    /**
     * Add something as a visitor and keep the token the API hands back.
     */
    protected function guestCart(ProductVariant $variant, int $quantity = 1): string
    {
        return $this->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => $quantity])
            ->assertCreated()
            ->json('data.token');
    }

    protected function withCart(string $token): static
    {
        return $this->withHeader(CartResolver::HEADER, $token);
    }

    public function test_a_visitor_gets_a_cart_token_and_can_use_it_again(): void
    {
        $variant = $this->variant();

        $token = $this->guestCart($variant, 2);
        $this->assertNotEmpty($token);

        $this->withCart($token)->getJson(route('api.v1.cart.show'))
            ->assertOk()
            ->assertJsonPath('data.item_count', 2)
            ->assertJsonPath('data.items.0.variant_id', $variant->id)
            ->assertJsonPath('data.totals.subtotal', 20_000)
            ->assertJsonPath('data.token', null);

        // Only the hash is stored.
        $this->assertNull(Cart::query()->sole()->token_hash === $token ? 'plain token stored' : null);
    }

    public function test_the_cart_is_empty_without_a_token(): void
    {
        $this->getJson(route('api.v1.cart.show'))
            ->assertOk()
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.totals.grand_total', 0);
    }

    public function test_an_unknown_token_is_refused_so_the_frontend_can_forget_it(): void
    {
        $this->withCart(str_repeat('a', 40))
            ->getJson(route('api.v1.cart.show'))
            ->assertNotFound()
            ->assertJsonPath('code', 'CART_TOKEN_INVALID');
    }

    public function test_adding_the_same_item_again_adds_to_its_quantity(): void
    {
        $variant = $this->variant();
        $token = $this->guestCart($variant, 2);

        $this->withCart($token)->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => 3])
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.quantity', 5);
    }

    public function test_a_cart_never_holds_more_than_is_in_stock(): void
    {
        $variant = $this->variant(stock: 4);
        $token = $this->guestCart($variant, 4);

        $this->withCart($token)->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => 1])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');
    }

    public function test_order_limits_are_honoured(): void
    {
        $variant = $this->variant(attributes: ['min_order_qty' => 5, 'max_order_qty' => 10]);

        $this->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => 3])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'QUANTITY_OUT_OF_RANGE');

        $token = $this->guestCart($variant, 5);

        $this->withCart($token)->patchJson(route('api.v1.cart.items.update', 1), ['quantity' => 11])
            ->assertJsonPath('code', 'QUANTITY_OUT_OF_RANGE');
    }

    public function test_something_taken_off_sale_cannot_be_added_and_is_flagged_in_the_cart(): void
    {
        $variant = $this->variant();
        $token = $this->guestCart($variant);

        $variant->product()->update(['status' => 'hidden']);

        $this->withCart($token)->getJson(route('api.v1.cart.show'))
            ->assertJsonPath('data.items.0.available', false)
            ->assertJsonPath('data.totals.subtotal', 0);

        $this->withCart($token)->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VARIANT_UNAVAILABLE');
    }

    public function test_saved_for_later_is_kept_but_left_out_of_the_total(): void
    {
        $variant = $this->variant();
        $token = $this->guestCart($variant, 2);
        $itemId = $this->withCart($token)->getJson(route('api.v1.cart.show'))->json('data.items.0.id');

        $this->withCart($token)->postJson(route('api.v1.cart.items.save', $itemId))
            ->assertOk()
            ->assertJsonPath('data.items', [])
            ->assertJsonCount(1, 'data.saved_for_later')
            ->assertJsonPath('data.totals.subtotal', 0);

        $this->withCart($token)->postJson(route('api.v1.cart.items.unsave', $itemId))
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.totals.subtotal', 20_000);
    }

    public function test_a_line_is_removed(): void
    {
        $variant = $this->variant();
        $token = $this->guestCart($variant);
        $itemId = $this->withCart($token)->getJson(route('api.v1.cart.show'))->json('data.items.0.id');

        $this->withCart($token)->deleteJson(route('api.v1.cart.items.destroy', $itemId))
            ->assertOk()
            ->assertJsonPath('data.items', []);
    }

    public function test_a_price_change_is_pointed_out_rather_than_charged_quietly(): void
    {
        $variant = $this->variant(price: 10_000);
        $token = $this->guestCart($variant);

        $variant->forceFill(['price' => 12_000])->save();

        $this->withCart($token)->getJson(route('api.v1.cart.show'))
            ->assertJsonPath('data.items.0.price_changed', true)
            ->assertJsonPath('data.items.0.price_when_added', 10_000)
            ->assertJsonPath('data.items.0.unit_price', 12_000);
    }

    public function test_a_coupon_comes_off_the_total_and_can_be_taken_away(): void
    {
        $variant = $this->variant(price: 100_000);
        Coupon::query()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 1000]);
        $token = $this->guestCart($variant, 2);

        $this->withCart($token)->putJson(route('api.v1.cart.coupon.apply'), ['code' => 'save10'])
            ->assertOk()
            ->assertJsonPath('data.coupon.code', 'SAVE10')
            ->assertJsonPath('data.totals.discount', 20_000)
            ->assertJsonPath('data.totals.grand_total', 180_000);

        $this->withCart($token)->deleteJson(route('api.v1.cart.coupon.remove'))
            ->assertOk()
            ->assertJsonPath('data.coupon', null)
            ->assertJsonPath('data.totals.grand_total', 200_000);
    }

    public function test_an_unusable_coupon_is_refused_when_applied(): void
    {
        $variant = $this->variant(price: 10_000);
        Coupon::query()->create(['code' => 'BIG', 'type' => 'fixed', 'value' => 5_000, 'min_purchase' => 500_000]);
        $token = $this->guestCart($variant);

        $this->withCart($token)->putJson(route('api.v1.cart.coupon.apply'), ['code' => 'BIG'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'COUPON_MINIMUM_NOT_MET');

        $this->withCart($token)->putJson(route('api.v1.cart.coupon.apply'), ['code' => 'NOPE'])
            ->assertJsonPath('code', 'COUPON_INVALID');
    }

    public function test_a_coupon_that_stops_applying_is_set_aside_with_a_note(): void
    {
        $variant = $this->variant(price: 100_000);
        Coupon::query()->create(['code' => 'OVER50', 'type' => 'fixed', 'value' => 10_000, 'min_purchase' => 150_000]);
        $token = $this->guestCart($variant, 2);

        $this->withCart($token)->putJson(route('api.v1.cart.coupon.apply'), ['code' => 'OVER50'])
            ->assertOk()
            ->assertJsonPath('data.totals.discount', 10_000);

        $itemId = $this->withCart($token)->getJson(route('api.v1.cart.show'))->json('data.items.0.id');

        $this->withCart($token)->patchJson(route('api.v1.cart.items.update', $itemId), ['quantity' => 1])
            ->assertOk()
            ->assertJsonPath('data.coupon', null)
            ->assertJsonPath('data.totals.discount', 0)
            ->assertJsonPath('data.totals.grand_total', 100_000);

        $this->assertStringContainsString('at least', (string) $this->withCart($token)->getJson(route('api.v1.cart.show'))->json('data.coupon_error'));
    }

    public function test_a_visitors_cart_is_folded_into_their_account_when_they_sign_in(): void
    {
        $shared = $this->variant(price: 10_000);
        $guestOnly = $this->variant(price: 20_000);
        $customer = User::factory()->customer()->create();
        $token = $this->tokenFor($customer);

        // The customer already had something in their own cart.
        $this->withToken($token)->postJson(route('api.v1.cart.items.store'), ['variant_id' => $shared->id, 'quantity' => 1])->assertCreated();

        // As a visitor: the sign-in token must not travel with these calls.
        $this->asFreshRequest()->withoutToken();
        $guestToken = $this->guestCart($shared, 2);
        $this->withCart($guestToken)->postJson(route('api.v1.cart.items.store'), ['variant_id' => $guestOnly->id, 'quantity' => 1])->assertOk();

        $this->asFreshRequest()
            ->withToken($token)
            ->withCart($guestToken)
            ->postJson(route('api.v1.cart.claim'))
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.item_count', 4);

        // Claiming twice changes nothing.
        $this->asFreshRequest()
            ->withToken($token)
            ->withCart($guestToken)
            ->postJson(route('api.v1.cart.claim'))
            ->assertOk()
            ->assertJsonPath('data.item_count', 4);
    }

    public function test_one_customer_cannot_touch_another_customers_cart(): void
    {
        $variant = $this->variant();
        $ada = User::factory()->customer()->create();
        $eve = User::factory()->customer()->create();

        $this->withToken($this->tokenFor($ada))
            ->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id])
            ->assertCreated();

        $itemId = Cart::query()->sole()->items()->value('id');

        $this->asFreshRequest()
            ->withToken($this->tokenFor($eve))
            ->patchJson(route('api.v1.cart.items.update', $itemId), ['quantity' => 5])
            ->assertNotFound();
    }

    public function test_an_invalid_token_is_refused_rather_than_treated_as_a_visitor(): void
    {
        $this->withToken('ecom_not-a-real-token')
            ->getJson(route('api.v1.cart.show'))
            ->assertUnauthorized();
    }

    public function test_the_cart_does_not_query_per_line(): void
    {
        $token = $this->guestCart($this->variant());

        for ($i = 0; $i < 9; $i++) {
            $this->withCart($token)->postJson(route('api.v1.cart.items.store'), ['variant_id' => $this->variant()->id])->assertOk();
        }

        $this->assertQueryCountAtMost(12, fn () => $this->withCart($token)->getJson(route('api.v1.cart.show')))
            ->assertJsonCount(10, 'data.items');
    }
}
