<?php

namespace Tests\Feature\Shop;

use App\Enums\IncompleteOrderStatus;
use App\Models\Category;
use App\Models\IncompleteOrder;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\User;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

/**
 * The frontend reports carts and Buy Now forms before they are ordered, so
 * the shop can ring the customer if they never are.
 */
class IncompleteOrderTest extends ApiTestCase
{
    protected Location $district;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->seed(BangladeshLocationSeeder::class);

        $this->district = Location::query()->where('level', 'district')->where('name', 'Dhaka')->sole();

        $zone = ShippingZone::query()->create([
            'name' => 'Inside Dhaka',
            'type' => 'inside_city',
            'rate_basis' => 'flat',
            'is_default' => true,
            'delivery_days_min' => 1,
            'delivery_days_max' => 2,
        ]);
        $zone->rates()->create(['range_from' => 0, 'charge' => 6_000]);
    }

    protected function variant(string $name = 'CO2 Extinguisher', int $price = 100_000): ProductVariant
    {
        $category = Category::factory()->create();
        $variant = Product::factory()->create(['category_id' => $category->id, 'name' => $name])->variants()->firstOrFail();
        $variant->forceFill(['price' => $price, 'discount_price' => null, 'stock' => 20])->save();

        return $variant;
    }

    protected function customer(string $phone = '+8801712345678'): User
    {
        return User::factory()->customer()->withPhone($phone)->create(['name' => 'Rafi Ahmed']);
    }

    public function test_a_signed_in_customers_cart_is_kept_by_their_account(): void
    {
        $extinguisher = $this->variant('CO2 Extinguisher', 100_000);
        $blanket = $this->variant('Fire Blanket', 25_000);
        $customer = $this->customer();
        $someoneElse = $this->customer('+8801812345678');

        $this->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.incomplete-orders.store'), [
                'source' => 'cart',
                // Who it is comes from the token, never from the body.
                'user_id' => $someoneElse->id,
                'is_logged_in' => true,
                'items' => [
                    ['variant_id' => $extinguisher->id, 'quantity' => 2],
                    ['variant_id' => $blanket->id, 'quantity' => 1],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.source', 'cart')
            ->assertJsonPath('data.subtotal', 225_000)
            ->assertJsonCount(2, 'data.items');

        $record = IncompleteOrder::query()->with('items')->sole();

        $this->assertSame($customer->id, $record->user_id);
        $this->assertNull($record->phone, 'Nothing was typed; the account says who to call.');
        $this->assertSame(['CO2 Extinguisher', 'Fire Blanket'], $record->items->pluck('product_name')->all());
        $this->assertSame([100_000, 25_000], $record->items->pluck('unit_price')->all());
    }

    public function test_every_later_report_updates_the_same_record_and_replaces_its_products(): void
    {
        $extinguisher = $this->variant('CO2 Extinguisher');
        $blanket = $this->variant('Fire Blanket', 25_000);
        $token = $this->tokenFor($this->customer());

        $this->withToken($token)->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'cart',
            'items' => [['variant_id' => $extinguisher->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->withToken($token)->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'cart',
            'items' => [['variant_id' => $blanket->id, 'quantity' => 3]],
        ])
            ->assertOk()
            ->assertJsonPath('data.items.0.variant_id', $blanket->id)
            ->assertJsonPath('data.items.0.quantity', 3)
            ->assertJsonPath('data.subtotal', 75_000);

        $this->assertSame(1, IncompleteOrder::query()->count());
        $this->assertSame(['Fire Blanket'], IncompleteOrder::query()->sole()->items()->pluck('product_name')->all());
    }

    public function test_a_visitor_must_give_a_mobile_number(): void
    {
        $variant = $this->variant();

        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'buy_now',
            'name' => 'Rafi Ahmed',
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');

        $this->assertSame(0, IncompleteOrder::query()->count());
    }

    public function test_buy_now_with_only_a_mobile_number_is_enough(): void
    {
        $variant = $this->variant();

        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'buy_now',
            'phone' => '01712345678',
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])->assertCreated();

        // An empty form, as a frontend sends it: blanks, nulls, an empty address.
        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'buy_now',
            'phone' => '01712345678',
            'name' => '',
            'email' => null,
            'note' => '',
            'address' => ['line1' => '', 'line2' => null, 'area' => '', 'district_id' => null, 'postcode' => ''],
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])->assertOk();

        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'buy_now',
            'phone' => '01712345678',
            'address' => null,
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])->assertOk();

        $record = IncompleteOrder::query()->sole();

        $this->assertSame('+8801712345678', $record->phone);
        $this->assertNull($record->name);
        $this->assertNull($record->email);
        $this->assertNull($record->address_line1);
        $this->assertNull($record->district_id);
    }

    public function test_a_visitors_form_is_kept_as_far_as_they_filled_it_in(): void
    {
        $variant = $this->variant();

        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'buy_now',
            'phone' => '01712345678',
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])->assertCreated();

        // The next field arrives on its own; what was typed before stays.
        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'buy_now',
            'phone' => '+880 1712-345678',
            'name' => 'Rafi Ahmed',
            'address' => ['line1' => 'House 12, Road 4', 'district_id' => $this->district->id],
            'items' => [['variant_id' => $variant->id, 'quantity' => 2]],
        ])->assertOk();

        $record = IncompleteOrder::query()->sole();

        $this->assertNull($record->user_id);
        $this->assertSame('+8801712345678', $record->phone, 'Stored the way orders store it, so the two can be matched.');
        $this->assertSame('Rafi Ahmed', $record->name);
        $this->assertSame('House 12, Road 4', $record->address_line1);
        $this->assertSame($this->district->id, $record->district_id);
        $this->assertSame(2, $record->items()->sole()->quantity);
    }

    public function test_a_cart_and_a_buy_now_are_two_records(): void
    {
        $variant = $this->variant();

        foreach (['cart', 'buy_now'] as $source) {
            $this->postJson(route('api.v1.incomplete-orders.store'), [
                'source' => $source,
                'phone' => '01712345678',
                'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
            ])->assertCreated();
        }

        $this->assertSame(2, IncompleteOrder::query()->count());
    }

    public function test_emptying_the_cart_removes_it_and_the_next_item_starts_again(): void
    {
        $variant = $this->variant();
        $token = $this->tokenFor($this->customer());

        $this->withToken($token)->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'cart',
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->withToken($token)->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'cart',
            'items' => [],
        ])->assertNoContent();

        $this->assertSame(0, IncompleteOrder::query()->count());
        $this->assertSoftDeleted(IncompleteOrder::withTrashed()->sole());

        $this->withToken($token)->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'cart',
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])->assertCreated();
    }

    public function test_items_must_be_real_products(): void
    {
        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'cart',
            'phone' => '01712345678',
            'items' => [['variant_id' => 999_999, 'quantity' => 1]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.variant_id');

        $this->postJson(route('api.v1.incomplete-orders.store'), ['source' => 'basket', 'phone' => '01712345678'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source', 'items']);
    }

    public function test_placing_the_order_with_buy_now_converts_the_visitors_record(): void
    {
        $variant = $this->variant();

        $this->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'buy_now',
            'phone' => '01712345678',
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])->assertCreated();

        $number = $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $variant->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => [
                'name' => 'Rafi Ahmed',
                'phone' => '01712345678',
                'line1' => 'House 12, Road 4',
                'district_id' => $this->district->id,
            ],
            'payment_method' => 'cod',
        ])->assertCreated()->json('data.number');

        $record = IncompleteOrder::query()->with('order')->sole();

        $this->assertSame(IncompleteOrderStatus::Converted, $record->status);
        $this->assertSame($number, $record->order?->number);
        $this->assertNotNull($record->converted_at);
        $this->assertNull($record->open_key);
    }

    public function test_checking_out_converts_the_customers_cart_but_not_their_buy_now(): void
    {
        $variant = $this->variant();
        $customer = $this->customer();
        $token = $this->tokenFor($customer);

        foreach (['cart', 'buy_now'] as $source) {
            $this->withToken($token)->postJson(route('api.v1.incomplete-orders.store'), [
                'source' => $source,
                'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
            ])->assertCreated();
        }

        $this->withToken($token)
            ->postJson(route('api.v1.cart.items.store'), ['variant_id' => $variant->id, 'quantity' => 1])
            ->assertCreated();

        $this->withToken($token)->postJson(route('api.v1.checkout.store'), [
            'address' => [
                'name' => 'Rafi Ahmed',
                'phone' => '01712345678',
                'line1' => 'House 12, Road 4',
                'district_id' => $this->district->id,
            ],
            'payment_method' => 'cod',
        ])->assertCreated();

        $statuses = IncompleteOrder::query()->pluck('status', 'source')->map(static fn (IncompleteOrderStatus $status): string => $status->value)->all();

        $this->assertSame(['cart' => 'converted', 'buy_now' => 'open'], $statuses);

        // The next cart is a new record, not the converted one reopened.
        $this->withToken($token)->postJson(route('api.v1.incomplete-orders.store'), [
            'source' => 'cart',
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame(3, IncompleteOrder::query()->count());
    }
}
