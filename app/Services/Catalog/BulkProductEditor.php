<?php

namespace App\Services\Catalog;

use App\Enums\ActivityLogName;
use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\StockService;
use App\Services\Money\Money;
use Illuminate\Support\Facades\DB;

/**
 * One change applied to many products at once: status, flags, prices, stock,
 * or deletion.
 *
 * Each product still goes through the models, so every individual change is
 * in the activity log and the storefront cache is refreshed - bulk is only a
 * shortcut for the person clicking, never for the audit trail.
 */
class BulkProductEditor
{
    public const array FLAGS = [
        'featured' => 'is_featured',
        'trending' => 'is_trending',
        'new_arrival' => 'is_new_arrival',
        'best_seller' => 'is_best_seller',
    ];

    public function __construct(
        protected ProductWriter $writer,
        protected ProductSummaryRefresher $summary,
        protected StockService $stock,
        protected AuditLogger $audit,
    ) {}

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $payload  the action's own fields, validated
     * @return int how many products were changed
     */
    public function apply(string $action, array $ids, array $payload, User $user): int
    {
        $count = DB::transaction(function () use ($action, $ids, $payload, $user): int {
            $products = Product::query()->whereIn('id', $ids)->get();

            foreach ($products as $product) {
                match ($action) {
                    'status' => $this->writer->update($product, ['status' => $payload['status']]),
                    'flag' => $product->update([self::FLAGS[(string) $payload['flag']] => (bool) $payload['value']]),
                    'price' => $this->reprice($product, (string) $payload['mode'], (int) $payload['value']),
                    'stock' => $this->restock($product, (string) $payload['mode'], (int) $payload['value'], $user),
                    'delete' => $this->writer->delete($product),
                    default => null,
                };
            }

            return $products->count();
        });

        $this->audit->record(
            ActivityLogName::Admin,
            'bulk_'.$action,
            "Bulk {$action} on {$count} product(s)",
            properties: ['product_ids' => $ids, 'payload' => $payload],
            causer: $user,
        );

        return $count;
    }

    /**
     * Change every active variant's price. A discount that the new price
     * would no longer undercut is dropped, never left above the price.
     */
    protected function reprice(Product $product, string $mode, int $value): void
    {
        foreach ($product->variants()->where('is_active', true)->get() as $variant) {
            /** @var ProductVariant $variant */
            $price = match ($mode) {
                'set' => $value,
                'increase_percent' => $variant->price + Money::percentOf($variant->price, $value),
                'decrease_percent' => $variant->price - Money::percentOf($variant->price, $value),
                'increase_amount' => $variant->price + $value,
                'decrease_amount' => $variant->price - $value,
                default => $variant->price,
            };

            $variant->price = max(0, $price);

            if ($variant->discount_price !== null && $variant->discount_price >= $variant->price) {
                $variant->discount_price = null;
            }

            $variant->save();
        }

        $this->summary->refresh($product);
    }

    protected function restock(Product $product, string $mode, int $value, User $user): void
    {
        foreach ($product->variants()->where('is_active', true)->get(['id', 'stock']) as $variant) {
            $target = $mode === 'add' ? $variant->stock + $value : $value;

            $this->stock->setTo($variant->id, $target, StockMovementType::Adjustment, note: 'Bulk stock update', user: $user);
        }
    }
}
