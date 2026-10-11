<?php

namespace App\Models;

use App\Enums\CourierName;
use App\Enums\ShipmentState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A parcel booked with a courier for an order. Amounts in poisha.
 *
 * @property int $id
 * @property int $order_id
 * @property CourierName $courier
 * @property bool $is_sandbox
 * @property string $consignment_id
 * @property string|null $tracking_code
 * @property ShipmentState $state
 * @property string|null $courier_status
 * @property int $cod_amount
 * @property int $weight_grams
 * @property int|null $delivery_charge
 * @property array<string, mixed>|null $delivery_area
 * @property string|null $note
 * @property array<string, mixed>|null $payload
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $synced_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read Order|null $order
 */
class Shipment extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'courier' => CourierName::class,
            'state' => ShipmentState::class,
            'is_sandbox' => 'boolean',
            'cod_amount' => 'integer',
            'weight_grams' => 'integer',
            'delivery_charge' => 'integer',
            'delivery_area' => 'array',
            'payload' => 'array',
            'synced_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * The member of staff who booked it.
     *
     * @return BelongsTo<User, $this>
     */
    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * Where the customer can follow the parcel on the courier's own site.
     * Test parcels have no public page.
     */
    public function trackingUrl(): ?string
    {
        if ($this->is_sandbox) {
            return null;
        }

        return match ($this->courier) {
            CourierName::Steadfast => $this->tracking_code === null ? null : 'https://steadfast.com.bd/t/'.rawurlencode($this->tracking_code),
            CourierName::Pathao => 'https://merchant.pathao.com/tracking?consignment_id='.rawurlencode($this->consignment_id),
            CourierName::Redx => 'https://redx.com.bd/track-parcel/?trackingId='.rawurlencode($this->consignment_id),
        };
    }
}
