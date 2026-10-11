<?php

namespace App\Services\Couriers;

use App\Enums\ShipmentState;

/**
 * Where the courier says a parcel is: its own word for it, and what that means
 * to the shop.
 */
final readonly class CourierStatus
{
    public function __construct(
        public string $raw,
        public ShipmentState $state,
        public ?int $deliveryCharge = null,
    ) {}
}
