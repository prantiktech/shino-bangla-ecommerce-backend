<?php

namespace App\Services\Couriers;

/**
 * The courier's answer to a booking: its reference for the parcel and, when
 * it says, what it will charge (in poisha).
 */
final readonly class BookedParcel
{
    /**
     * @param  array<string, mixed>  $payload  the courier's answer, kept for disputes
     */
    public function __construct(
        public string $consignmentId,
        public ?string $trackingCode,
        public ?string $status,
        public ?int $deliveryCharge,
        public array $payload,
    ) {}
}
