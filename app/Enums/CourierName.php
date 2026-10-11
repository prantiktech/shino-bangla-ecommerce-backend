<?php

namespace App\Enums;

/**
 * The couriers the shop can book parcels with.
 *
 * Each one asks for different keys and a different amount of address detail:
 * Steadfast reads the address as written, while Pathao and RedX want it as
 * places from their own lists, picked when the parcel is booked.
 */
enum CourierName: string
{
    case Steadfast = 'steadfast';
    case Pathao = 'pathao';
    case Redx = 'redx';

    public function label(): string
    {
        return match ($this) {
            self::Steadfast => 'Steadfast',
            self::Pathao => 'Pathao Courier',
            self::Redx => 'RedX',
        };
    }

    /**
     * The keys the courier issues, as the settings screen should ask for them.
     * A secret is never shown again in full once saved.
     *
     * @return array<string, array{label: string, secret: bool}>
     */
    public function credentialFields(): array
    {
        return match ($this) {
            self::Steadfast => [
                'api_key' => ['label' => 'API key', 'secret' => true],
                'secret_key' => ['label' => 'Secret key', 'secret' => true],
            ],
            self::Pathao => [
                'client_id' => ['label' => 'Client ID', 'secret' => true],
                'client_secret' => ['label' => 'Client secret', 'secret' => true],
                'username' => ['label' => 'Merchant email', 'secret' => false],
                'password' => ['label' => 'Merchant password', 'secret' => true],
            ],
            self::Redx => [
                'access_token' => ['label' => 'API access token', 'secret' => true],
            ],
        };
    }

    /**
     * Choices that are not secret but must be made before booking: which of
     * the merchant's pickup points the courier collects from.
     *
     * @return array<string, array{label: string, required: bool}>
     */
    public function optionFields(): array
    {
        return match ($this) {
            self::Steadfast => [],
            self::Pathao => ['store_id' => ['label' => 'Pickup store', 'required' => true]],
            self::Redx => ['pickup_store_id' => ['label' => 'Pickup store', 'required' => false]],
        };
    }

    /**
     * Whether the courier runs a test server. Steadfast does not: every
     * booking through it is a real parcel.
     */
    public function supportsSandbox(): bool
    {
        return $this !== self::Steadfast;
    }

    /**
     * What the shipping screen must ask for besides the parcel itself: the
     * place, chosen from the courier's own list.
     *
     * @return list<string>
     */
    public function areaFields(): array
    {
        return match ($this) {
            self::Steadfast => [],
            self::Pathao => ['city_id', 'zone_id', 'area_id'],
            self::Redx => ['area_id'],
        };
    }
}
