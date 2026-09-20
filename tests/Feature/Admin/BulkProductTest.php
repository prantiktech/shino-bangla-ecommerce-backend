<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

class BulkProductTest extends ApiTestCase
{
    protected function editor(PermissionName ...$extra): string
    {
        return $this->tokenFor(User::factory()->withPermissions(PermissionName::ProductsUpdate, ...$extra)->create());
    }

    public function test_many_products_are_hidden_at_once(): void
    {
        $products = Product::factory()->count(3)->create();

        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.products.bulk'), ['action' => 'status', 'ids' => $products->modelKeys(), 'status' => 'hidden'])
            ->assertOk()
            ->assertJsonPath('data.products', 3);

        $this->assertSame(3, Product::query()->where('status', 'hidden')->count());
        // Every product's change is logged individually, plus one summary.
        $this->assertSame(3, Activity::query()->where('subject_type', 'product')->where('event', 'updated')->count());
        $this->assertSame(1, Activity::query()->where('event', 'bulk_status')->count());
    }

    public function test_a_flag_is_set_on_many_products(): void
    {
        $products = Product::factory()->count(2)->create();

        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.products.bulk'), ['action' => 'flag', 'ids' => $products->modelKeys(), 'flag' => 'featured', 'value' => true])
            ->assertOk();

        $this->assertSame(2, Product::query()->where('is_featured', true)->count());
    }

    public function test_a_percentage_price_rise_rounds_to_the_poisha_and_drops_discounts_it_overtakes(): void
    {
        $product = Product::factory()->create();
        $variant = $product->variants()->firstOrFail();
        $variant->forceFill(['price' => 10_000, 'discount_price' => 9_000])->save();

        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.products.bulk'), [
                'action' => 'price', 'ids' => [$product->id], 'mode' => 'decrease_percent', 'value' => 1250,
            ])
            ->assertOk();

        $variant->refresh();
        $this->assertSame(8_750, $variant->price);
        $this->assertNull($variant->discount_price, 'A discount above the new price must not survive.');
        $this->assertSame(8_750, $product->refresh()->min_price);
    }

    public function test_bulk_stock_changes_need_the_inventory_permission_and_are_recorded(): void
    {
        $product = Product::factory()->create();
        $product->variants()->update(['stock' => 5]);

        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.products.bulk'), ['action' => 'stock', 'ids' => [$product->id], 'mode' => 'add', 'value' => 10])
            ->assertForbidden();

        $this->asFreshRequest()
            ->withToken($this->editor(PermissionName::InventoryAdjust))
            ->postJson(route('api.v1.admin.products.bulk'), ['action' => 'stock', 'ids' => [$product->id], 'mode' => 'add', 'value' => 10])
            ->assertOk();

        $this->assertSame(15, $product->variants()->firstOrFail()->stock);
        $this->assertSame('Bulk stock update', StockMovement::query()->sole()->note);
    }

    public function test_bulk_deleting_needs_the_delete_permission(): void
    {
        $products = Product::factory()->count(2)->create();

        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.products.bulk'), ['action' => 'delete', 'ids' => $products->modelKeys()])
            ->assertForbidden();

        $this->asFreshRequest()
            ->withToken($this->editor(PermissionName::ProductsDelete))
            ->postJson(route('api.v1.admin.products.bulk'), ['action' => 'delete', 'ids' => $products->modelKeys()])
            ->assertOk();

        $this->assertSame(0, Product::query()->count());
        $this->assertSame(2, Product::withTrashed()->count());
    }

    public function test_at_most_500_products_at_a_time(): void
    {
        $this->withToken($this->editor())
            ->postJson(route('api.v1.admin.products.bulk'), ['action' => 'status', 'ids' => range(1, 501), 'status' => 'hidden'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);
    }
}
