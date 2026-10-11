<?php

namespace App\Services\Couriers;

use App\Exceptions\CourierRequestFailedException;
use App\Models\Shipment;

/**
 * One courier's API. Every method either answers or throws
 * {@see CourierRequestFailedException}; nothing returns half an answer.
 */
interface CourierClient
{
    /**
     * Book a parcel, and get back the courier's reference for it.
     */
    public function book(ParcelRequest $parcel): BookedParcel;

    /**
     * Ask the courier where a parcel is now.
     */
    public function status(Shipment $shipment): CourierStatus;

    /**
     * The courier's places to deliver to, for the shipping screen. What the
     * filters mean depends on the courier: Pathao narrows city, zone, area;
     * RedX searches one flat list.
     *
     * @param  array<string, int|string>  $filters
     * @return list<array<string, mixed>> each with at least `id` and `name`
     */
    public function areas(array $filters = []): array;

    /**
     * The merchant's pickup points registered with the courier.
     *
     * @return list<array<string, mixed>> each with `id`, `name` and `address`
     */
    public function stores(): array;

    /**
     * Make one harmless request, to prove the keys work.
     */
    public function check(): void;

    /**
     * Whether this client talks to the courier's test server.
     */
    public function isSandbox(): bool;
}
