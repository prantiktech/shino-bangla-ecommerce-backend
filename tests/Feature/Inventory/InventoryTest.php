<?php

namespace Tests\Feature\Inventory;

use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseEntry;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Catalog\ProductWriter;
use Tests\ApiTestCase;

class InventoryTest extends ApiTestCase
{
    protected function stockKeeper(PermissionName ...$extra): User
    {
        return User::factory()->withPermissions(PermissionName::InventoryView, PermissionName::InventoryAdjust, ...$extra)->create();
    }

    protected function variant(int $stock, ?int $threshold = null, ?int $cost = null): ProductVariant
    {
        $variant = Product::factory()->create()->variants()->firstOrFail();
        $variant->forceFill(['stock' => $stock, 'low_stock_threshold' => $threshold, 'cost_price' => $cost])->save();

        return $variant;
    }

    public function test_the_list_shows_each_variants_stock_status(): void
    {
        $out = $this->variant(0);
        $low = $this->variant(3);
        $customLow = $this->variant(15, threshold: 20);
        $fine = $this->variant(50);
        $token = $this->tokenFor($this->stockKeeper());

        $this->withToken($token)->getJson(route('api.v1.admin.inventory.index'))
            ->assertOk()
            ->assertJsonPath('data.*.variant_id', [$out->id, $low->id, $customLow->id, $fine->id])
            ->assertJsonPath('data.*.stock_status', ['out', 'low', 'low', 'in']);

        $this->withToken($token)->getJson(route('api.v1.admin.inventory.index', ['status' => 'low']))
            ->assertJsonPath('data.*.variant_id', [$low->id, $customLow->id]);
    }

    public function test_the_summary_values_stock_at_cost_and_says_what_is_uncosted(): void
    {
        $this->variant(10, cost: 1500);
        $this->variant(4, cost: 200);
        $this->variant(0, cost: 999);
        $this->variant(7);

        $this->withToken($this->tokenFor($this->stockKeeper()))
            ->getJson(route('api.v1.admin.inventory.summary'))
            ->assertOk()
            ->assertJsonPath('data.units_in_stock', 21)
            ->assertJsonPath('data.stock_value', 15800)
            ->assertJsonPath('data.uncosted_variants', 1)
            ->assertJsonPath('data.out_of_stock', 1)
            ->assertJsonPath('data.low_stock', 1);
    }

    public function test_a_stocktake_sets_the_count_and_is_recorded_with_who_and_why(): void
    {
        $variant = $this->variant(10);
        $user = $this->stockKeeper();

        $this->withToken($this->tokenFor($user))
            ->postJson(route('api.v1.admin.inventory.adjust'), [
                'variant_id' => $variant->id, 'mode' => 'set', 'quantity' => 7, 'note' => 'Monthly count',
            ])
            ->assertOk()
            ->assertJsonPath('data.stock', 7);

        $movement = StockMovement::query()->sole();
        $this->assertSame(-3, $movement->quantity);
        $this->assertSame('Monthly count', $movement->note);
        $this->assertSame($user->id, $movement->user_id);
    }

    public function test_removing_more_than_is_there_is_refused(): void
    {
        $variant = $this->variant(2);

        $response = $this->withToken($this->tokenFor($this->stockKeeper()))
            ->postJson(route('api.v1.admin.inventory.adjust'), [
                'variant_id' => $variant->id, 'mode' => 'add', 'quantity' => -5, 'note' => 'Damaged',
            ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK');

        // The key itself contains a dot, so it is read directly rather than by path.
        $this->assertSame(['Only 2 left.'], $response->json('errors')["stock.{$variant->id}"]);

        $this->assertSame(2, $variant->refresh()->stock);
    }

    public function test_editing_stock_in_the_product_form_goes_into_the_history(): void
    {
        $product = app(ProductWriter::class)->create([
            'name' => 'Bolt', 'category_id' => Category::factory()->create()->id, 'option_type_id' => null,
            'variants' => [['sku' => 'B-1', 'price' => 100, 'stock' => 40]],
        ]);
        $variant = $product->variants()->firstOrFail();

        app(ProductWriter::class)->update($product, [
            'option_type_id' => null,
            'variants' => [['id' => $variant->id, 'sku' => 'B-1', 'price' => 100, 'stock' => 25]],
        ]);

        $this->withToken($this->tokenFor($this->stockKeeper()))
            ->getJson(route('api.v1.admin.inventory.movements', ['variant_id' => $variant->id]))
            ->assertJsonPath('data.*.type', ['adjustment', 'initial'])
            ->assertJsonPath('data.*.balance_after', [25, 40]);
    }

    public function test_a_delivery_adds_stock_and_can_update_the_cost_price(): void
    {
        $a = $this->variant(5, cost: 100);
        $b = $this->variant(0);
        $user = $this->stockKeeper(PermissionName::InventoryReceive);

        $this->withToken($this->tokenFor($user))
            ->postJson(route('api.v1.admin.inventory.purchases.store'), [
                'reference_no' => 'INV-2031',
                'supplier_name' => 'Dhaka Fasteners Ltd',
                'received_on' => now()->toDateString(),
                'update_cost_price' => true,
                'items' => [
                    ['variant_id' => $a->id, 'quantity' => 20, 'unit_cost' => 120],
                    ['variant_id' => $b->id, 'quantity' => 3, 'unit_cost' => 5000],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.total_cost', 17400)
            ->assertJsonCount(2, 'data.items');

        $this->assertSame(25, $a->refresh()->stock);
        $this->assertSame(120, $a->cost_price);
        $this->assertSame(3, $b->refresh()->stock);

        $movement = StockMovement::query()->where('product_variant_id', $a->id)->sole();
        $this->assertSame('purchase', $movement->type->value);
        $this->assertSame('purchase_entry', $movement->reference_type);
        $this->assertSame(PurchaseEntry::query()->sole()->id, $movement->reference_id);
        $this->assertSame('Purchase INV-2031', $movement->note);
    }

    public function test_receiving_stock_needs_its_own_permission(): void
    {
        $variant = $this->variant(0);

        $this->withToken($this->tokenFor($this->stockKeeper()))
            ->postJson(route('api.v1.admin.inventory.purchases.store'), [
                'received_on' => now()->toDateString(),
                'items' => [['variant_id' => $variant->id, 'quantity' => 1]],
            ])
            ->assertForbidden();
    }

    public function test_the_inventory_list_does_not_query_per_variant(): void
    {
        Product::factory()->count(20)->withVariants(2)->create();
        $token = $this->tokenFor($this->stockKeeper());

        $this->assertQueryCountAtMost(12, fn () => $this->withToken($token)->getJson(route('api.v1.admin.inventory.index', ['per_page' => 40])))
            ->assertJsonCount(40, 'data');
    }
}
