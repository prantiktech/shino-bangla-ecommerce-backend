<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\IncompleteOrder;
use App\Models\IncompleteOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An unfinished cart or Buy Now form, as staff see it before ringing.
 *
 * `contact` is who to call: what the customer typed, falling back to their
 * account when they were signed in. `customer` is that account as it is now
 * (null for a visitor); `address` is only ever what they typed. Money in
 * poisha.
 *
 * @mixin IncompleteOrder
 */
class IncompleteOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $account = $this->relationLoaded('user') ? $this->user : null;

        return [
            'id' => $this->id,
            'status' => $this->status,
            'source' => $this->source,
            'is_logged_in' => $this->user_id !== null,
            'contact' => [
                'name' => $this->name ?? $account?->name,
                'phone' => $this->phone ?? $account?->phone,
                'email' => $this->email ?? $account?->email,
            ],
            'customer' => $this->whenLoaded('user', fn (): ?array => $account === null ? null : [
                'id' => $account->id,
                'name' => $account->name,
                'phone' => $account->phone,
                'email' => $account->email,
                'is_active' => (bool) $account->is_active,
                'deleted' => $account->trashed(),
            ]),
            'address' => [
                'line1' => $this->address_line1,
                'line2' => $this->address_line2,
                'area' => $this->area,
                'district_id' => $this->district_id,
                'district' => $this->whenLoaded('district', fn () => $this->district?->name),
                'postcode' => $this->postcode,
            ],
            'note' => $this->note,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(static fn (IncompleteOrderItem $item): array => [
                'product_id' => $item->product_id,
                'variant_id' => $item->product_variant_id,
                'product_name' => $item->product_name,
                'variant_label' => $item->variant_label,
                'sku' => $item->sku,
                'image_url' => $item->image_url,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
            ])->all()),
            'items_count' => $this->whenLoaded('items', fn (): int => (int) $this->items->sum('quantity')),
            'subtotal' => $this->whenLoaded('items', fn (): int => $this->subtotal()),
            'admin_note' => $this->admin_note,
            'contacted_by' => $this->whenLoaded('contactedBy', fn () => $this->contactedBy === null ? null : [
                'id' => $this->contactedBy->id,
                'name' => $this->contactedBy->name,
            ]),
            'contacted_at' => $this->contacted_at,
            'order' => $this->whenLoaded('order', fn () => $this->order === null ? null : [
                'id' => $this->order->id,
                'number' => $this->order->number,
            ]),
            'converted_at' => $this->converted_at,
            'created_at' => $this->created_at,
            'last_activity_at' => $this->last_activity_at,
        ];
    }
}
