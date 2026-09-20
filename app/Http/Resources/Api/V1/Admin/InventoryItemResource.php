<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Enums\SettingKey;
use App\Models\ProductVariant;
use App\Services\Settings\SettingsRepository;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A variant as a line on the inventory screen. `stock_status` is `out`,
 * `low` (at or below its threshold) or `in`. Money in poisha.
 *
 * @mixin ProductVariant
 */
class InventoryItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $threshold = $this->low_stock_threshold ?? app(SettingsRepository::class)->integer(SettingKey::LowStockThreshold);
        $value = $this->relationLoaded('optionValues') ? $this->optionValues->first() : null;

        return [
            'variant_id' => $this->id,
            'sku' => $this->sku,
            'label' => $value?->label(),
            'product' => $this->whenLoaded('product', fn () => $this->product === null ? null : [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'status' => $this->product->status->value,
            ]),
            'stock' => $this->stock,
            'low_stock_threshold' => $this->low_stock_threshold,
            'effective_threshold' => $threshold,
            'stock_status' => match (true) {
                $this->stock <= 0 => 'out',
                $this->stock <= $threshold => 'low',
                default => 'in',
            },
            'cost_price' => $this->cost_price,
            'is_active' => $this->is_active,
        ];
    }
}
