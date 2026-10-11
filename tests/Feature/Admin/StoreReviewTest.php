<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Enums\ReviewSource;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

/**
 * Reviews staff enter from the back office: published at once, counted in the
 * product's rating, and on the storefront indistinguishable from a
 * customer's - while the shop's own records still say where each came from.
 */
class StoreReviewTest extends ApiTestCase
{
    protected function staff(PermissionName ...$permissions): string
    {
        return $this->tokenFor(User::factory()->withPermissions(...$permissions)->create(['name' => 'Karim Staff']));
    }

    protected function writer(): string
    {
        return $this->staff(PermissionName::ReviewsView, PermissionName::ReviewsCreate, PermissionName::ReviewsModerate);
    }

    public function test_a_staff_review_is_published_at_once_and_counted(): void
    {
        $product = Product::factory()->create();

        $this->withToken($this->writer())
            ->postJson(route('api.v1.admin.reviews.store'), [
                'product_id' => $product->id,
                'reviewer_name' => 'Rahim Uddin',
                'rating' => 4,
                'comment' => 'Arrived in two days, works well.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.is_visible', true)
            ->assertJsonPath('data.source', 'store')
            ->assertJsonPath('data.reviewer_name', 'Rahim Uddin')
            ->assertJsonPath('data.author_name', 'Rahim Uddin')
            ->assertJsonPath('data.created_by', 'Karim Staff')
            ->assertJsonPath('data.edited_by_shop', false);

        $product->refresh();
        $this->assertSame(1, $product->rating_count);
        $this->assertEquals(4, $product->rating_avg);

        $this->assertSame(1, Activity::query()->where('event', 'review_created')->count());
    }

    public function test_the_storefront_shows_a_staff_review_exactly_like_a_customers(): void
    {
        $product = Product::factory()->create();

        $this->withToken($this->writer())->postJson(route('api.v1.admin.reviews.store'), [
            'product_id' => $product->id,
            'reviewer_name' => 'Rahim Uddin',
            'rating' => 5,
        ])->assertCreated();

        $customer = User::factory()->customer()->create(['name' => 'Nusrat Jahan']);
        $this->asFreshRequest()->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), ['product_id' => $product->id, 'rating' => 4])
            ->assertCreated();
        Review::query()->where('user_id', $customer->id)->sole()->forceFill(['status' => 'approved', 'approved_at' => now()])->save();

        $page = $this->asFreshRequest()->withoutToken()
            ->getJson(route('api.v1.catalog.products.reviews', $product->slug))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $rows = $page->json('data');
        $this->assertIsArray($rows);

        $byAuthor = [];

        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $byAuthor[(string) $row['author']] = $row;
        }

        $this->assertArrayHasKey('Rahim U.', $byAuthor);
        $this->assertArrayHasKey('Nusrat J.', $byAuthor);
        $this->assertSame(array_keys($byAuthor['Rahim U.']), array_keys($byAuthor['Nusrat J.']));
        $this->assertFalse($byAuthor['Rahim U.']['is_edited']);
        $this->assertStringNotContainsString('store', (string) $page->getContent());
    }

    public function test_staff_may_enter_several_reviews_for_one_product(): void
    {
        $product = Product::factory()->create();
        $token = $this->writer();

        foreach (['Rahim Uddin', 'Sadia Islam'] as $name) {
            $this->withToken($token)->postJson(route('api.v1.admin.reviews.store'), [
                'product_id' => $product->id, 'reviewer_name' => $name, 'rating' => 5,
            ])->assertCreated();
        }

        $this->assertSame(2, Review::query()->where('source', ReviewSource::Store)->count());

        $this->withToken($token)
            ->getJson(route('api.v1.admin.reviews.index', ['status' => 'approved', 'source' => 'store']))
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->withToken($token)
            ->getJson(route('api.v1.admin.reviews.index', ['status' => 'approved', 'source' => 'customer']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_a_staff_review_can_be_edited_name_and_all_without_looking_edited(): void
    {
        $product = Product::factory()->create();
        $token = $this->writer();

        $id = $this->withToken($token)->postJson(route('api.v1.admin.reviews.store'), [
            'product_id' => $product->id, 'reviewer_name' => 'Rahim Uddin', 'rating' => 5, 'comment' => 'Good',
        ])->json('data.id');

        $this->withToken($token)
            ->putJson(route('api.v1.admin.reviews.update', $id), ['reviewer_name' => 'Rahim Ahmed', 'comment' => 'Very good', 'rating' => 4])
            ->assertOk()
            ->assertJsonPath('data.reviewer_name', 'Rahim Ahmed')
            ->assertJsonPath('data.comment', 'Very good')
            ->assertJsonPath('data.edited_by_shop', false);

        $this->assertEquals(4, $product->refresh()->rating_avg);
    }

    public function test_a_customers_review_keeps_their_own_name(): void
    {
        $product = Product::factory()->create();
        $customer = User::factory()->customer()->create();

        $id = $this->withToken($this->tokenFor($customer))
            ->postJson(route('api.v1.me.reviews.store'), ['product_id' => $product->id, 'rating' => 4])
            ->json('data.id');

        $this->asFreshRequest()->withToken($this->writer())
            ->putJson(route('api.v1.admin.reviews.update', $id), ['reviewer_name' => 'Somebody else', 'comment' => 'Edited'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reviewer_name');
    }

    public function test_entering_reviews_needs_its_own_permission(): void
    {
        $product = Product::factory()->create();
        $moderator = $this->staff(PermissionName::ReviewsView, PermissionName::ReviewsModerate);

        $this->withToken($moderator)
            ->postJson(route('api.v1.admin.reviews.store'), ['product_id' => $product->id, 'reviewer_name' => 'Rahim', 'rating' => 5])
            ->assertForbidden();

        $this->asFreshRequest()->withToken($this->writer())
            ->postJson(route('api.v1.admin.reviews.store'), ['product_id' => $product->id, 'rating' => 5])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reviewer_name');
    }
}
