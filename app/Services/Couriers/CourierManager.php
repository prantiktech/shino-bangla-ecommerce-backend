<?php

namespace App\Services\Couriers;

use App\Enums\CourierName;
use App\Exceptions\CourierUnavailableException;
use App\Models\CourierAccount;

/**
 * Hands out a client for a courier, built from the keys the owner entered.
 *
 * Booking needs the courier switched on. Following a parcel already booked
 * does not: switching a courier off stops new parcels, not tracking the ones
 * it is still carrying.
 */
class CourierManager
{
    /**
     * A client for booking. Refused unless the courier is switched on and set up.
     *
     * @throws CourierUnavailableException
     */
    public function forBooking(CourierName $courier): CourierClient
    {
        $account = CourierAccount::for($courier);

        if (! $account->is_enabled) {
            throw new CourierUnavailableException($courier);
        }

        return $this->client($account);
    }

    /**
     * A client whenever the keys are there, switched on or not.
     *
     * @throws CourierUnavailableException
     */
    public function client(CourierAccount $account): CourierClient
    {
        if (! $account->isConfigured()) {
            throw new CourierUnavailableException($account->courier, 'has not been given all of its keys');
        }

        return match ($account->courier) {
            CourierName::Steadfast => new SteadfastClient($account),
            CourierName::Pathao => new PathaoClient($account),
            CourierName::Redx => new RedxClient($account),
        };
    }

    /**
     * The couriers staff may book with right now.
     *
     * @return list<CourierAccount>
     */
    public function usable(): array
    {
        return array_values(CourierAccount::query()
            ->where('is_enabled', true)
            ->get()
            ->filter(static fn (CourierAccount $account): bool => $account->isConfigured())
            ->sortBy(static fn (CourierAccount $account): int => array_search($account->courier, CourierName::cases(), true) ?: 0)
            ->all());
    }
}
