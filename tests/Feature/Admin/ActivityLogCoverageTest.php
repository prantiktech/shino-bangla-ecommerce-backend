<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderSource;
use App\Enums\PaymentMethod;
use App\Enums\RoleName;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\HomeSection;
use App\Models\Media;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalog\ProductWriter;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\ApiTestCase;

/**
 * Every change staff make reaches the activity log, and can be found there -
 * read back through the log's own endpoints, as the back office reads it,
 * not just looked up in the table.
 */
class ActivityLogCoverageTest extends ApiTestCase
{
    protected User $admin;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->admin = User::factory()->withRole(RoleName::SuperAdmin)->create(['name' => 'Owner']);
        $this->token = $this->tokenFor($this->admin);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<JsonResponse>
     */
    protected function log(array $query = []): TestResponse
    {
        return $this->withToken($this->token)->getJson(route('api.v1.admin.activity-log.index', $query))->assertOk();
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    protected function history(string $type, int $id): TestResponse
    {
        return $this->withToken($this->token)->getJson(route('api.v1.admin.activity-log.subject', ['type' => $type, 'id' => $id]))->assertOk();
    }

    /**
     * The one entry for an event, as the log endpoint shows it.
     *
     * @return array<string, mixed>
     */
    protected function entry(string $event): array
    {
        $entries = $this->log(['event' => $event])->json('data');
        $this->assertIsArray($entries);
        $this->assertCount(1, $entries, "Expected one {$event} entry.");
        $this->assertIsArray($entries[0]);
        $this->assertSame('admin', $entries[0]['log']);
        $this->assertSame($this->admin->id, $entries[0]['causer']['id'] ?? null, "{$event} names who did it.");

        return $entries[0];
    }

    protected function product(string $name = 'CO2 Extinguisher', string $sku = 'FE-CO2'): Product
    {
        return app(ProductWriter::class)->create([
            'name' => $name,
            'category_id' => Category::factory()->create()->id,
            'variants' => [['sku' => $sku, 'price' => 100_000, 'stock' => 10]],
        ]);
    }

    protected function order(): Order
    {
        $variant = $this->product()->variants()->firstOrFail();

        return app(PlaceOrder::class)->place(new OrderDraft(
            lines: [['variant' => $variant->load('product'), 'quantity' => 1]],
            customer: null,
            contactName: 'Rafi Ahmed',
            contactPhone: '+8801712345678',
            contactEmail: null,
            shippingAddress: ['name' => 'Rafi Ahmed', 'phone' => '+8801712345678', 'line1' => 'House 12'],
            billingAddress: null,
            districtId: null,
            paymentMethod: PaymentMethod::CashOnDelivery,
            source: OrderSource::BuyNow,
        ));
    }

    public function test_an_orders_status_and_payment_changes_are_found_under_order(): void
    {
        $order = $this->order();

        $this->withToken($this->token)->postJson(route('api.v1.admin.orders.status', $order), ['status' => 'confirmed'])->assertOk();
        $this->withToken($this->token)->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'partially_paid', 'amount' => 20_000])->assertOk();
        $this->withToken($this->token)->postJson(route('api.v1.admin.orders.payment', $order), ['payment_status' => 'paid'])->assertOk();

        $history = $this->history('order', $order->id)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.*.event', ['payment_status', 'payment_status', 'order_status'])
            ->assertJsonPath('data.0.subject', ['type' => 'order', 'id' => $order->id])
            ->assertJsonPath('data.0.causer.name', 'Owner')
            ->assertJsonPath('data.2.changes', ['old' => ['status' => 'pending'], 'new' => ['status' => 'confirmed']]);

        $this->assertSame(['payment_status' => 'paid', 'amount_paid' => 100_000], $history->json('data.0.changes.new'));

        // The main log's filter takes the same name, and the class name a
        // link built from an older response would carry still works.
        $this->log(['subject_type' => 'order', 'subject_id' => $order->id])->assertJsonCount(3, 'data');
        $this->history('App\\Models\\Order', $order->id)->assertJsonCount(3, 'data');

        // Records stored under an alias answer to it as before.
        $product = Product::query()->firstOrFail();
        $this->withToken($this->token)->putJson(route('api.v1.admin.products.update', $product), ['name' => 'Renamed'])->assertOk();
        $this->history('product', $product->id)->assertJsonPath('data.0.subject.type', 'product');
    }

    public function test_editing_deactivating_and_deleting_a_customer_is_logged(): void
    {
        $customer = User::factory()->customer()->create(['name' => 'Nusrat']);

        $this->withToken($this->token)->putJson(route('api.v1.admin.customers.update', $customer->id), ['name' => 'Nusrat Jahan'])->assertOk();
        $this->withToken($this->token)->putJson(route('api.v1.admin.customers.update', $customer->id), ['is_active' => false])->assertOk();
        // Saving what is already there is not a change.
        $this->withToken($this->token)->putJson(route('api.v1.admin.customers.update', $customer->id), ['is_active' => false])->assertOk();

        $history = $this->history('user', $customer->id)->assertJsonCount(2, 'data');
        $this->assertSame('Deactivated customer Nusrat Jahan', $history->json('data.0.description'));
        $this->assertSame(['old' => ['is_active' => true], 'new' => ['is_active' => false]], $history->json('data.0.changes'));
        $this->assertTrue($history->json('data.0.context.signed_out'));
        $this->assertSame(['old' => ['name' => 'Nusrat'], 'new' => ['name' => 'Nusrat Jahan']], $history->json('data.1.changes'));

        $this->withToken($this->token)->deleteJson(route('api.v1.admin.customers.destroy', $customer->id))->assertNoContent();

        $deleted = $this->entry('customer_deleted');
        $this->assertSame('Nusrat Jahan', $deleted['changes']['old']['name'] ?? null);
        $this->assertArrayNotHasKey('password', $deleted['changes']['old'] ?? []);
    }

    public function test_answering_and_deleting_a_contact_message_is_logged(): void
    {
        $message = new ContactMessage;
        $message->forceFill(['name' => 'Karim', 'email' => 'karim@example.com', 'subject' => 'Bulk order', 'message' => 'Do you sell 50 at once?'])->save();

        $this->withToken($this->token)->postJson(route('api.v1.admin.contact-messages.replied', $message))->assertOk();
        $this->assertSame('Marked the message from Karim as replied', $this->entry('contact_message_replied')['description']);

        $this->withToken($this->token)->deleteJson(route('api.v1.admin.contact-messages.destroy', $message))->assertNoContent();
        $this->assertSame('Bulk order', $this->entry('contact_message_deleted')['changes']['old']['subject'] ?? null);
    }

    public function test_stock_adjustments_and_purchases_are_logged(): void
    {
        $variant = ProductVariant::query()->whereKey($this->product()->variants()->value('id'))->firstOrFail();

        $this->withToken($this->token)->postJson(route('api.v1.admin.inventory.adjust'), [
            'variant_id' => $variant->id, 'mode' => 'set', 'quantity' => 7, 'note' => 'Monthly count',
        ])->assertOk();

        $adjusted = $this->entry('stock_adjusted');
        $this->assertSame(['old' => ['stock' => 10], 'new' => ['stock' => 7]], $adjusted['changes']);
        $this->assertSame('Monthly count', $adjusted['context']['note'] ?? null);
        $this->assertSame(['type' => 'product_variant', 'id' => $variant->id], $adjusted['subject']);

        $this->withToken($this->token)->postJson(route('api.v1.admin.inventory.purchases.store'), [
            'reference_no' => 'INV-2031',
            'supplier_name' => 'Dhaka Fasteners Ltd',
            'received_on' => now()->toDateString(),
            'items' => [['variant_id' => $variant->id, 'quantity' => 20, 'unit_cost' => 120]],
        ])->assertCreated();

        $purchase = $this->entry('purchase_recorded');
        $this->assertSame('Purchase INV-2031 received: 20 units across 1 variants', $purchase['description']);
        $this->assertSame('Dhaka Fasteners Ltd', $purchase['changes']['new']['supplier_name'] ?? null);
        $this->assertSame(2400, $purchase['changes']['new']['total_cost'] ?? null);
    }

    public function test_reordering_the_home_page_is_logged(): void
    {
        $featured = new HomeSection;
        $featured->forceFill(['type' => 'featured', 'title' => 'Featured', 'position' => 0])->save();
        $newsletter = new HomeSection;
        $newsletter->forceFill(['type' => 'newsletter', 'position' => 1])->save();

        $this->withToken($this->token)->putJson(route('api.v1.admin.home-sections.reorder'), ['ids' => [$newsletter->id, $featured->id]])->assertOk();

        $this->assertSame([
            'old' => ['order' => ["#{$featured->id} Featured", "#{$newsletter->id} newsletter"]],
            'new' => ['order' => ["#{$newsletter->id} newsletter", "#{$featured->id} Featured"]],
        ], $this->entry('home_sections_reordered')['changes']);

        // The same order again changes nothing.
        $this->withToken($this->token)->putJson(route('api.v1.admin.home-sections.reorder'), ['ids' => [$newsletter->id, $featured->id]])->assertOk();
        $this->log(['event' => 'home_sections_reordered'])->assertJsonCount(1, 'data');
    }

    public function test_a_products_links_tags_and_images_are_logged_when_they_alone_change(): void
    {
        $product = $this->product();
        $other = $this->product('Fire Blanket', 'FB-1');
        [$main, $gallery] = Media::factory()->count(2)->create()->all();

        $this->withToken($this->token)->putJson(route('api.v1.admin.products.links', $product), ['related' => [$other->id]])->assertOk();
        $this->assertSame(['old' => ['related' => []], 'new' => ['related' => [$other->id]]], $this->entry('product_links_updated')['changes']);

        $this->withToken($this->token)->putJson(route('api.v1.admin.products.update', $product), ['tags' => ['office', 'co2']])->assertOk();
        $this->assertSame(['old' => ['tags' => []], 'new' => ['tags' => ['co2', 'office']]], $this->entry('tags_updated')['changes']);

        $this->withToken($this->token)->putJson(route('api.v1.admin.products.update', $product), [
            'main_image_id' => $main->id,
            'gallery_image_ids' => [$gallery->id],
        ])->assertOk();

        $images = $this->log(['event' => 'images_updated', 'subject_type' => 'product', 'subject_id' => $product->id])
            ->assertJsonCount(2, 'data')
            ->json('data');
        $this->assertIsArray($images);
        $this->assertSame(['old' => ['gallery' => []], 'new' => ['gallery' => [$gallery->url]]], $images[0]['changes']);
        $this->assertSame(['old' => ['main' => []], 'new' => ['main' => [$main->url]]], $images[1]['changes']);

        // Sending the same again is not a change, and none of it was a change
        // to the product's own columns, which is why it needs its own entry.
        $this->withToken($this->token)->putJson(route('api.v1.admin.products.update', $product), [
            'tags' => ['co2', 'office'],
            'main_image_id' => $main->id,
        ])->assertOk();
        $this->log(['event' => 'images_updated'])->assertJsonCount(2, 'data');
        $this->log(['event' => 'tags_updated'])->assertJsonCount(1, 'data');
        $this->log(['event' => 'updated', 'subject_type' => 'product', 'subject_id' => $product->id])->assertJsonCount(0, 'data');
    }

    public function test_creating_a_product_with_images_and_tags_is_one_entry(): void
    {
        $media = Media::factory()->create();

        $this->withToken($this->token)->postJson(route('api.v1.admin.products.store'), [
            'name' => 'Smoke Alarm',
            'category_id' => Category::factory()->create()->id,
            'option_type_id' => null,
            'tags' => ['alarm'],
            'main_image_id' => $media->id,
            'variants' => [['sku' => 'SA-1', 'price' => 50_000, 'stock' => 3]],
        ])->assertCreated();

        $this->log(['event' => 'images_updated'])->assertJsonCount(0, 'data');
        $this->log(['event' => 'tags_updated'])->assertJsonCount(0, 'data');
    }

    public function test_moving_a_category_within_its_parent_is_logged(): void
    {
        $first = Category::factory()->create(['name' => 'Extinguishers']);
        $second = Category::factory()->create(['name' => 'Alarms']);

        $this->withToken($this->token)->putJson(route('api.v1.admin.categories.move', $second), ['parent_id' => null, 'position' => 0])->assertOk();

        $moved = $this->entry('category_moved');
        $this->assertSame('Moved Alarms from position 2 to 1', $moved['description']);
        $this->assertSame(['type' => 'category', 'id' => $second->id], $moved['subject']);
        $this->assertSame(['old' => ['position' => 1], 'new' => ['position' => 0]], $moved['changes']);

        // A change of parent is already the category's own "updated" entry.
        $this->withToken($this->token)->putJson(route('api.v1.admin.categories.move', $first), ['parent_id' => $second->id])->assertOk();
        $this->log(['event' => 'category_moved'])->assertJsonCount(1, 'data');
        $this->log(['event' => 'updated', 'subject_type' => 'category', 'subject_id' => $first->id])
            ->assertJsonPath('data.0.changes.new.parent_id', $second->id);
    }
}
