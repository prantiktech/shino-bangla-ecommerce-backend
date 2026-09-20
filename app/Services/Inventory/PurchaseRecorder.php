<?php

namespace App\Services\Inventory;

use App\Enums\StockMovementType;
use App\Models\ProductVariant;
use App\Models\PurchaseEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Records stock received from a supplier and adds it to the shelf.
 */
class PurchaseRecorder
{
    public function __construct(protected StockService $stock) {}

    /**
     * @param  array{reference_no?: string|null, supplier_name?: string|null, received_on: string, note?: string|null, update_cost_price?: bool, items: list<array{variant_id: int, quantity: int, unit_cost?: int|null}>}  $data
     */
    public function record(array $data, User $user): PurchaseEntry
    {
        return DB::transaction(function () use ($data, $user): PurchaseEntry {
            $entry = PurchaseEntry::query()->create([
                'reference_no' => $data['reference_no'] ?? null,
                'supplier_name' => $data['supplier_name'] ?? null,
                'received_on' => $data['received_on'],
                'note' => $data['note'] ?? null,
                'user_id' => $user->id,
            ]);

            $changes = [];
            $total = 0;

            foreach ($data['items'] as $item) {
                $entry->items()->create([
                    'product_variant_id' => $item['variant_id'],
                    'quantity' => $item['quantity'],
                    'unit_cost' => $item['unit_cost'] ?? null,
                ]);

                $changes[$item['variant_id']] = ($changes[$item['variant_id']] ?? 0) + $item['quantity'];
                $total += $item['quantity'] * ($item['unit_cost'] ?? 0);

                // Through the model, so the cost change is in the activity log.
                if (($data['update_cost_price'] ?? false) && isset($item['unit_cost'])) {
                    ProductVariant::query()->find($item['variant_id'])?->update(['cost_price' => $item['unit_cost']]);
                }
            }

            $entry->forceFill(['total_cost' => $total])->save();

            $label = $entry->reference_no !== null ? "Purchase {$entry->reference_no}" : "Purchase #{$entry->id}";
            $this->stock->apply($changes, StockMovementType::Purchase, $entry, $label, $user);

            return $entry;
        });
    }
}
