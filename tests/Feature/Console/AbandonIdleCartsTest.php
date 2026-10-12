<?php

namespace Tests\Feature\Console;

use App\Enums\CartStatus;
use App\Models\Cart;
use App\Models\Product;
use App\Models\User;
use App\Services\Cart\CartResolver;
use Illuminate\Support\Facades\Artisan;
use Tests\ApiTestCase;

/**
 * The nightly job closing visitor carts nobody has touched in a while.
 */
class AbandonIdleCartsTest extends ApiTestCase
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function cart(array $attributes): Cart
    {
        $cart = new Cart;
        $cart->forceFill($attributes + ['status' => CartStatus::Active])->save();

        return $cart;
    }

    public function test_only_idle_active_visitor_carts_are_abandoned(): void
    {
        config(['security.visitor_cart_ttl_days' => 30]);

        $idle = $this->cart(['token_hash' => hash('sha256', 'idle'), 'last_activity_at' => now()->subDays(31)]);
        $neverTouched = $this->cart(['token_hash' => hash('sha256', 'never'), 'last_activity_at' => null, 'created_at' => now()->subDays(40)]);
        $recent = $this->cart(['token_hash' => hash('sha256', 'recent'), 'last_activity_at' => now()->subDays(29)]);
        $customers = $this->cart(['user_id' => User::factory()->customer()->create()->id, 'last_activity_at' => now()->subYear()]);
        $converted = $this->cart(['token_hash' => hash('sha256', 'converted'), 'status' => CartStatus::Converted, 'last_activity_at' => now()->subYear()]);

        $this->assertSame(0, Artisan::call('carts:abandon-idle'));

        $this->assertSame(CartStatus::Abandoned, $idle->refresh()->status);
        $this->assertSame(CartStatus::Abandoned, $neverTouched->refresh()->status);
        $this->assertSame(CartStatus::Active, $recent->refresh()->status);
        $this->assertSame(CartStatus::Active, $customers->refresh()->status);
        $this->assertSame(CartStatus::Converted, $converted->refresh()->status);
        $this->assertSame(5, Cart::query()->count());
    }

    public function test_an_abandoned_carts_token_stops_working_and_a_new_cart_can_be_started(): void
    {
        $variant = Product::factory()->create()->variants()->firstOrFail();
        $variant->forceFill(['stock' => 10, 'price' => 10_000])->save();

        $token = $this->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => 1])
            ->assertCreated()
            ->json('data.token');
        $this->assertIsString($token);

        $this->travel(31)->days();
        Artisan::call('carts:abandon-idle');

        $this->withHeader(CartResolver::HEADER, $token)
            ->getJson(route('api.v1.cart.show'))
            ->assertNotFound()
            ->assertJsonPath('code', 'CART_TOKEN_INVALID');

        $this->withHeaders([CartResolver::HEADER => ''])
            ->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => 1])
            ->assertCreated()
            ->assertJsonPath('data.token', fn (mixed $new): bool => is_string($new) && $new !== $token);
    }
}
