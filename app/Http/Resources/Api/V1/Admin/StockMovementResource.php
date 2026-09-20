<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of stock history. `quantity` is signed; `balance_after` is the
 * stock right after it.
 *
 * @mixin StockMovement
 */
class StockMovementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'variant_id' => $this->product_variant_id,
            'sku' => $this->whenLoaded('variant', fn () => $this->variant?->sku),
            'type' => $this->type->value,
            'quantity' => $this->quantity,
            'balance_after' => $this->balance_after,
            'reference' => $this->reference_type === null ? null : ['type' => $this->reference_type, 'id' => $this->reference_id],
            'note' => $this->note,
            'user' => $this->whenLoaded('user', fn () => $this->user === null ? null : ['id' => $this->user->id, 'name' => $this->user->name]),
            'created_at' => $this->created_at->toAtomString(),
        ];
    }
}
