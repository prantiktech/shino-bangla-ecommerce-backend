<?php

namespace App\Jobs;

use App\Models\Shipment;
use App\Services\Couriers\ShipmentTracker;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Ask the courier where one parcel is, after its webhook said something
 * changed. Queued so the webhook answers at once - Pathao gives up after ten
 * seconds - and unique so a burst of webhooks for one parcel asks once.
 */
class SyncShipment implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 60;

    public function __construct(public Shipment $shipment) {}

    public function uniqueId(): string
    {
        return (string) $this->shipment->id;
    }

    public function handle(ShipmentTracker $tracker): void
    {
        $tracker->sync($this->shipment);
    }
}
