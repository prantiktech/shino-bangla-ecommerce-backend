<?php

namespace Tests\Feature\Inventory;

use App\Enums\CacheNamespace;
use App\Enums\StockMovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Services\Cache\CacheVersion;
use App\Services\Inventory\StockService;
use Tests\ApiTestCase;

class StockServiceTest extends ApiTestCase
{
    protected function variant(int $stock): ProductVariant
    {
        $variant = Product::factory()->create()->variants()->firstOrFail();
        $variant->forceFill(['stock' => $stock])->save();

        return $variant;
    }

    public function test_every_change_is_recorded_with_the_balance_after_it(): void
    {
        $variant = $this->variant(10);
        $stock = app(StockService::class);

        $stock->apply([$variant->id => -3], StockMovementType::Sale);
        $stock->apply([$variant->id => 5], StockMovementType::Purchase);
        $stock->setTo($variant, 2, StockMovementType::Adjustment, note: 'Stocktake');

        $this->assertSame(2, $variant->refresh()->stock);
        $this->assertSame(
            [[-3, 7, 'sale'], [5, 12, 'purchase'], [-10, 2, 'adjustment']],
            StockMovement::query()->orderBy('id')->get()->map(static fn (StockMovement $m): array => [$m->quantity, $m->balance_after, $m->type->value])->all(),
        );
    }

    public function test_stock_never_goes_below_zero_and_a_batch_is_all_or_nothing(): void
    {
        $plenty = $this->variant(10);
        $scarce = $this->variant(2);

        try {
            app(StockService::class)->apply([$plenty->id => -5, $scarce->id => -3], StockMovementType::Sale);
            $this->fail('Overselling was allowed.');
        } catch (InsufficientStockException $exception) {
            $this->assertSame([$scarce->id => 2], $exception->available);
        }

        $this->assertSame(10, $plenty->refresh()->stock, 'The whole batch must roll back.');
        $this->assertSame(2, $scarce->refresh()->stock);
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_setting_the_same_count_records_nothing(): void
    {
        $variant = $this->variant(4);

        $this->assertNull(app(StockService::class)->setTo($variant, 4, StockMovementType::Adjustment));
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_the_in_stock_flag_follows_without_flushing_the_storefront_cache(): void
    {
        $variant = $this->variant(1);
        $product = $variant->product()->firstOrFail();
        $versions = app(CacheVersion::class);
        $before = $versions->current(CacheNamespace::Catalog);

        app(StockService::class)->apply([$variant->id => -1], StockMovementType::Sale);

        $this->assertFalse($product->refresh()->in_stock);
        $this->assertSame($before, $versions->current(CacheNamespace::Catalog), 'A sale must not invalidate the whole catalogue cache.');
    }
}
