<?php

namespace App\Services\Inventory;

use App\Enums\StockMovementType;
use App\Exceptions\InsufficientStockException;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The only way stock changes.
 *
 * Every change locks the variant rows it touches, refuses to take stock below
 * zero, and writes a ledger entry with the balance after it - so the history
 * always explains the number on the shelf, and two shoppers can never both buy
 * the last one.
 *
 * Rows are always locked in ascending id order: two orders for the same items
 * then queue behind each other instead of deadlocking.
 */
class StockService
{
    /**
     * Change stock by signed amounts, all or nothing.
     *
     * A change that would leave any variant below zero refuses the whole
     * batch with every shortfall listed, unless the type is one that only
     * ever adds.
     *
     * @param  array<int, int>  $changes  variant id => signed quantity
     * @return list<StockMovement>
     *
     * @throws InsufficientStockException
     */
    public function apply(
        array $changes,
        StockMovementType $type,
        ?Model $reference = null,
        ?string $note = null,
        ?User $user = null,
    ): array {
        $changes = array_filter($changes, static fn (int $quantity): bool => $quantity !== 0);

        if ($changes === []) {
            return [];
        }

        return DB::transaction(function () use ($changes, $type, $reference, $note, $user): array {
            $variants = $this->lock(array_keys($changes));

            $short = [];

            foreach ($changes as $id => $quantity) {
                $stock = $variants->get($id)->stock ?? 0;

                if ($stock + $quantity < 0) {
                    $short[$id] = max(0, $stock);
                }
            }

            if ($short !== []) {
                throw new InsufficientStockException($short);
            }

            $movements = [];

            foreach ($changes as $id => $quantity) {
                $variant = $variants->get($id);

                if ($variant === null) {
                    continue;
                }

                $movements[] = $this->record($variant, $variant->stock + $quantity, $quantity, $type, $reference, $note, $user);
            }

            $this->refreshStockFlags(array_values(array_unique($variants->map(static fn (ProductVariant $variant): int => $variant->product_id)->all())));

            return $movements;
        });
    }

    /**
     * Set a variant's stock to an exact count - a stocktake, an edit in the
     * product form, an import. Records the difference; does nothing when the
     * count is unchanged.
     */
    public function setTo(
        ProductVariant|int $variant,
        int $quantity,
        StockMovementType $type,
        ?Model $reference = null,
        ?string $note = null,
        ?User $user = null,
    ): ?StockMovement {
        $id = $variant instanceof ProductVariant ? $variant->id : $variant;
        $quantity = max(0, $quantity);

        return DB::transaction(function () use ($id, $quantity, $type, $reference, $note, $user): ?StockMovement {
            $locked = $this->lock([$id])->get($id);

            if ($locked === null || $locked->stock === $quantity) {
                return null;
            }

            $movement = $this->record($locked, $quantity, $quantity - $locked->stock, $type, $reference, $note, $user);
            $this->refreshStockFlags([$locked->product_id]);

            return $movement;
        });
    }

    /**
     * Keep each product's "in stock" flag - what the storefront filters and
     * sorts on - in step with its variants, in one statement and without
     * firing model events: a sale must not flush the whole storefront cache.
     *
     * @param  list<int>  $productIds
     */
    public function refreshStockFlags(array $productIds): void
    {
        if ($productIds === []) {
            return;
        }

        DB::table('products')
            ->whereIn('id', $productIds)
            ->update(['in_stock' => DB::raw(
                '(case when exists (select 1 from product_variants pv where pv.product_id = products.id '
                .'and pv.is_active = 1 and pv.deleted_at is null and pv.stock > 0) then 1 else 0 end)',
            )]);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, ProductVariant>
     */
    protected function lock(array $ids): Collection
    {
        sort($ids);

        return ProductVariant::withTrashed()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'product_id', 'stock'])
            ->keyBy('id');
    }

    protected function record(
        ProductVariant $variant,
        int $balance,
        int $quantity,
        StockMovementType $type,
        ?Model $reference,
        ?string $note,
        ?User $user,
    ): StockMovement {
        // A query-builder write: stock changes with every sale and must not
        // go through the model events that log staff edits and flush caches.
        DB::table('product_variants')->where('id', $variant->id)->update(['stock' => $balance]);
        $variant->stock = $balance;

        $actor = $user ?? $this->currentUser();

        return StockMovement::query()->create([
            'product_variant_id' => $variant->id,
            'type' => $type,
            'quantity' => $quantity,
            'balance_after' => $balance,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'note' => $note,
            'user_id' => $actor?->getKey(),
        ]);
    }

    protected function currentUser(): ?User
    {
        $user = request()->user();

        return $user instanceof User ? $user : null;
    }
}
