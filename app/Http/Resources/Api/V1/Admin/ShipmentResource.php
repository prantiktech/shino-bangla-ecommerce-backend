<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\Shipment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The parcel an order went out in. Amounts in poisha.
 *
 * `state` is the shop's word for where it is; `courier_status` is the
 * courier's own, shown as it was sent.
 *
 * @mixin Shipment
 */
class ShipmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'courier' => $this->courier,
            'courier_label' => $this->courier->label(),
            'is_sandbox' => $this->is_sandbox,
            'consignment_id' => $this->consignment_id,
            'tracking_code' => $this->tracking_code,
            'tracking_url' => $this->resource->trackingUrl(),
            'state' => $this->state,
            'courier_status' => $this->courier_status,
            'cod_amount' => $this->cod_amount,
            'weight_grams' => $this->weight_grams,
            'delivery_charge' => $this->delivery_charge,
            'delivery_area' => $this->delivery_area,
            'note' => $this->note,
            'booked_by' => $this->whenLoaded('bookedBy', fn () => $this->bookedBy === null ? null : [
                'id' => $this->bookedBy->id,
                'name' => $this->bookedBy->name,
            ]),
            'synced_at' => $this->synced_at,
            'finished_at' => $this->finished_at,
            'created_at' => $this->created_at,
        ];
    }
}
