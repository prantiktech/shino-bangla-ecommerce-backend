<?php

namespace Tests\Feature\Shop;

use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PermissionName;
use App\Enums\ReviewStatus;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\User;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Orders\OrderStatusService;
use Illuminate\Support\Facades\Notification;
use Tests\ApiTestCase;

/**
 * Reviews: who may write one, and what has to happen before anybody sees it.
 */
class ReviewTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    protected function variant(int $stock = 10): ProductVariant
    {
        $category = Category::factory()->create(['vat_rate_bp' => 0]);
        $variant = Product::factory()->create(['category_id' => $category->id])->variants()->firstOrFail();
        $variant->forceFill(['price' => 100_000, 'stock' => $stock])->save();

        return $variant->load('product');
    }

    /**
     * A customer with an order that has actually arrived.
     *
     * @return array{0: User, 1: Order, 2: ProductVariant}
     */
    protected function deliveredOrder(?ProductVariant $variant = null): array
    {
        $variant ??= $this->variant();
        $customer = User::factory()->customer()->withPhone('+88017'.random_int(10_000_000, 99_999_999))->create();

        $order = app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $variant, 'quantity' => 1]],
            customer: $customer,
            contactName: $customer->name,
            contactPhone: (string) $customer->phone,
            contactEmail: $customer->email,
            shippingAddress: ['name' => $customer->name, 'phone' => $customer->phone, 'line1' => 'House 12'],
            billingAddress: null,
            districtId: null,
            paymentMethod: PaymentMethod::CashOnDelivery,
            source: OrderSource::Cart,
        ));

        $statuses = app(OrderStatusService::class);

        foreach ([OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Packed, OrderStatus::Shipped, OrderStatus::Delivered] as $step) {
            $statuses->transition($order, $step);
        }

        return [$customer, $order->refresh(), $variant];
    }

    protected function moderator(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ReviewsView,
            PermissionName::ReviewsModerate,
        )->create());
    }

    public function test_only_a_delivered_order_earns_a_review(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();
        $productId = $variant->product_id;

        // Somebody who never bought it.
        $stranger = User::factory()->customer()->create();

        $this->asFreshRequest()->withToken($this->tokenFor($stranger))
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $productId,
                'order_id' => $order->id,
                'rating' => 5,
            ])->assertNotFound();

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $productId,
                'order_id' => $order->id,
                'rating' => 5,
                'comment' => 'Exactly as described.',
            ])->assertCreated()
            ->assertJsonPath('data.status', ReviewStatus::Pending->value);
    }

    public function test_an_order_that_has_not_arrived_yet_earns_nothing(): void
    {
        $variant = $this->variant();
        $customer = User::factory()->customer()->withPhone('+8801712345678')->create();

        $order = app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $variant, 'quantity' => 1]],
            customer: $customer,
            contactName: $customer->name,
            contactPhone: '+8801712345678',
            contactEmail: null,
            shippingAddress: ['name' => $customer->name, 'phone' => '+8801712345678', 'line1' => 'House 12'],
            billingAddress: null,
            districtId: null,
            paymentMethod: PaymentMethod::CashOnDelivery,
            source: OrderSource::Cart,
        ));

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $variant->product_id,
                'order_id' => $order->id,
                'rating' => 5,
            ])->assertNotFound();
    }

    public function test_stars_alone_are_a_perfectly_good_review(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();

        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $variant->product_id,
                'order_id' => $order->id,
                'rating' => 4,
            ])
            ->assertCreated()
            ->assertJsonPath('data.comment', null)
            ->assertJsonPath('data.rating', 4);
    }

    public function test_one_review_per_product_per_order(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();
        $token = $this->tokenFor($customer);

        $payload = ['product_id' => $variant->product_id, 'order_id' => $order->id, 'rating' => 5];

        $this->asFreshRequest()->withToken($token)->postJson(route('api.v1.me.reviews.store'), $payload)->assertCreated();

        // The second attempt finds nothing left to review.
        $this->asFreshRequest()->withToken($token)->postJson(route('api.v1.me.reviews.store'), $payload)->assertNotFound();

        $this->assertSame(1, Review::query()->count());
    }

    public function test_a_review_is_invisible_and_uncounted_until_it_is_approved(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();
        $product = $variant->product;

        $id = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $product?->id,
                'order_id' => $order->id,
                'rating' => 5,
                'comment' => 'Very good.',
            ])->assertCreated()->json('data.id');

        $this->getJson(route('api.v1.catalog.products.reviews', $product?->slug))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.summary.count', 0);

        $this->assertSame(0, (int) $product?->refresh()->rating_count);

        $this->asFreshRequest()->withToken($this->moderator())
            ->postJson(route('api.v1.admin.reviews.approve', $id))
            ->assertOk()
            ->assertJsonPath('data.status', ReviewStatus::Approved->value);

        $this->getJson(route('api.v1.catalog.products.reviews', $product?->slug))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.comment', 'Very good.')
            ->assertJsonPath('meta.summary.average', 5);

        $product?->refresh();

        $this->assertSame(1, (int) $product?->rating_count);
        $this->assertSame(5.0, (float) $product?->rating_avg);
    }

    public function test_hiding_an_approved_review_takes_it_off_the_shop_and_out_of_the_average(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();
        $product = $variant->product;
        $token = $this->moderator();

        $id = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $product?->id, 'order_id' => $order->id, 'rating' => 2,
            ])->assertCreated()->json('data.id');

        $this->asFreshRequest()->withToken($token)->postJson(route('api.v1.admin.reviews.approve', $id))->assertOk();
        $this->assertSame(1, (int) $product?->refresh()->rating_count);

        $this->asFreshRequest()->withToken($token)->postJson(route('api.v1.admin.reviews.hide', $id))
            ->assertOk()
            ->assertJsonPath('data.is_visible', false);

        $this->assertSame(0, (int) $product?->refresh()->rating_count);
        $this->getJson(route('api.v1.catalog.products.reviews', $product?->slug))->assertJsonCount(0, 'data');

        // And putting it back restores it - hiding is not rejecting.
        $this->asFreshRequest()->withToken($token)->deleteJson(route('api.v1.admin.reviews.unhide', $id))->assertOk();

        $this->assertSame(1, (int) $product?->refresh()->rating_count);
    }

    public function test_the_shop_can_edit_a_review_and_the_original_survives_in_the_log(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();

        $id = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $variant->product_id,
                'order_id' => $order->id,
                'rating' => 5,
                'comment' => 'Call me on 01712345678 for a better price.',
            ])->assertCreated()->json('data.id');

        $this->asFreshRequest()->withToken($this->moderator())
            ->putJson(route('api.v1.admin.reviews.update', $id), ['comment' => 'Good product.'])
            ->assertOk()
            ->assertJsonPath('data.comment', 'Good product.')
            ->assertJsonPath('data.edited_by_shop', true);

        $this->assertDatabaseHas('activity_log', ['event' => 'review_edited']);
    }

    public function test_a_customer_may_change_their_review_only_while_it_waits(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();
        $token = $this->tokenFor($customer);

        $id = $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $variant->product_id, 'order_id' => $order->id, 'rating' => 3,
            ])->assertCreated()->json('data.id');

        $this->asFreshRequest()->withToken($token)
            ->putJson(route('api.v1.me.reviews.update', $id), ['rating' => 5, 'comment' => 'Better than I thought.'])
            ->assertOk()
            ->assertJsonPath('data.rating', 5);

        $this->asFreshRequest()->withToken($this->moderator())
            ->postJson(route('api.v1.admin.reviews.approve', $id))->assertOk();

        $this->asFreshRequest()->withToken($token)
            ->putJson(route('api.v1.me.reviews.update', $id), ['rating' => 1])
            ->assertNotFound();
    }

    public function test_the_reviewable_list_shows_what_is_left_to_review(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();
        $token = $this->tokenFor($customer);

        $this->asFreshRequest()->withToken($token)
            ->getJson(route('api.v1.me.reviews.pending'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $variant->product_id);

        $this->asFreshRequest()->withToken($token)
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $variant->product_id, 'order_id' => $order->id, 'rating' => 5,
            ])->assertCreated();

        $this->asFreshRequest()->withToken($token)
            ->getJson(route('api.v1.me.reviews.pending'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_moderation_needs_its_permissions(): void
    {
        [$customer, $order, $variant] = $this->deliveredOrder();

        $id = $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), [
                'product_id' => $variant->product_id, 'order_id' => $order->id, 'rating' => 5,
            ])->assertCreated()->json('data.id');

        // Can read the queue, but not act on it.
        $reader = $this->tokenFor(User::factory()->withPermissions(PermissionName::ReviewsView)->create());

        $this->asFreshRequest()->withToken($reader)->getJson(route('api.v1.admin.reviews.index'))->assertOk();
        $this->asFreshRequest()->withToken($reader)->postJson(route('api.v1.admin.reviews.approve', $id))->assertForbidden();

        // Moderating is not the same as deleting.
        $this->asFreshRequest()->withToken($this->moderator())
            ->deleteJson(route('api.v1.admin.reviews.destroy', $id))
            ->assertForbidden();

        $remover = $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ReviewsView,
            PermissionName::ReviewsDelete,
        )->create());

        $this->asFreshRequest()->withToken($remover)
            ->deleteJson(route('api.v1.admin.reviews.destroy', $id))
            ->assertNoContent();

        $this->assertSoftDeleted('reviews', ['id' => $id]);
    }

    public function test_the_product_page_shows_how_many_gave_each_number_of_stars(): void
    {
        $variant = $this->variant(stock: 50);
        $product = $variant->product;
        $token = $this->moderator();

        foreach ([5, 5, 3] as $rating) {
            [$customer, $order] = $this->deliveredOrder($variant);

            $id = $this->asFreshRequest()->withToken($this->tokenFor($customer))
                ->postJson(route('api.v1.me.reviews.store'), [
                    'product_id' => $product?->id, 'order_id' => $order->id, 'rating' => $rating,
                ])->assertCreated()->json('data.id');

            $this->asFreshRequest()->withToken($token)->postJson(route('api.v1.admin.reviews.approve', $id))->assertOk();
        }

        $this->getJson(route('api.v1.catalog.products.reviews', $product?->slug))
            ->assertOk()
            ->assertJsonPath('meta.summary.count', 3)
            ->assertJsonPath('meta.summary.average', 4.33)
            ->assertJsonPath('meta.summary.breakdown.5', 2)
            ->assertJsonPath('meta.summary.breakdown.3', 1);
    }
}
