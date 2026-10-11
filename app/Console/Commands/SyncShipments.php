<?php

namespace App\Console\Commands;

use App\Models\Shipment;
use App\Services\Couriers\ShipmentTracker;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

/**
 * Asks the couriers about every parcel still on the road.
 *
 * Webhooks are what normally keep orders up to date, but one that is lost -
 * the server was restarting, the courier's panel has the wrong address - would
 * leave an order "shipped" for ever. This is the safety net. Parcels booked
 * longer ago than `couriers.track_for_days` are left alone: by then something
 * has gone wrong that a person needs to look at.
 */
#[Signature('shipments:sync')]
#[Description('Update parcels still with a courier')]
class SyncShipments extends Command
{
    public function handle(ShipmentTracker $tracker): int
    {
        $checked = 0;

        Shipment::query()
            ->whereNull('finished_at')
            ->where('created_at', '>=', now()->subDays((int) config('couriers.track_for_days')))
            ->chunkById(100, function (Collection $shipments) use ($tracker, &$checked): void {
                foreach ($shipments as $shipment) {
                    /** @var Shipment $shipment */
                    $tracker->sync($shipment);
                    $checked++;
                }
            });

        $this->components->info("Checked {$checked} parcel(s).");

        return self::SUCCESS;
    }
}
