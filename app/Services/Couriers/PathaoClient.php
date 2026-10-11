<?php

namespace App\Services\Couriers;

use App\Enums\CourierName;
use App\Enums\ShipmentState;
use App\Exceptions\CourierRequestFailedException;
use App\Models\Shipment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Pathao Courier (the Aladdin merchant API).
 *
 * Signing in takes four values - the client id and secret from the developer
 * page, and the merchant's own email and password - and gives back an access
 * token that is good for a long time. It is kept in the cache, encrypted, and
 * fetched again when it runs out or is refused.
 *
 * Every parcel is sent from one of the merchant's registered stores, chosen
 * once in the courier settings, to a city and zone (and optionally an area)
 * picked from Pathao's own lists on the shipping screen.
 */
class PathaoClient extends HttpCourierClient
{
    /** Normal delivery, as opposed to 12, on-demand. */
    protected const int DELIVERY_NORMAL = 48;

    /** A parcel, as opposed to 1, a document. */
    protected const int ITEM_PARCEL = 2;

    protected ?string $token = null;

    protected function courier(): CourierName
    {
        return CourierName::Pathao;
    }

    protected function baseUrl(): string
    {
        return $this->account->is_sandbox
            ? 'https://courier-api-sandbox.pathao.com'
            : 'https://api-hermes.pathao.com';
    }

    protected function authHeaders(): array
    {
        return ['Authorization' => 'Bearer '.$this->token()];
    }

    public function book(ParcelRequest $parcel): BookedParcel
    {
        $order = $parcel->order;

        $body = $this->call('POST', '/aladdin/api/v1/orders', array_filter([
            'store_id' => (int) $this->account->option('store_id'),
            'merchant_order_id' => $order->number,
            'recipient_name' => $this->recipientName($order),
            'recipient_phone' => $this->recipientPhone($order),
            'recipient_address' => $this->address($order, 220),
            'recipient_city' => $parcel->area['city_id'] ?? null,
            'recipient_zone' => $parcel->area['zone_id'] ?? null,
            'recipient_area' => $parcel->area['area_id'] ?? null,
            'delivery_type' => self::DELIVERY_NORMAL,
            'item_type' => self::ITEM_PARCEL,
            'special_instruction' => $parcel->note,
            'item_quantity' => max(1, (int) $order->items->sum('quantity')),
            'item_weight' => number_format(max(0.5, $parcel->weightGrams / 1000), 1, '.', ''),
            'item_description' => $this->description($order),
            'amount_to_collect' => $this->taka($parcel->codAmount),
        ], static fn (mixed $value): bool => $value !== null));

        $consignmentId = $this->text($body, 'data.consignment_id');

        if ($consignmentId === null) {
            throw new CourierRequestFailedException($this->courier(), $this->text($body, 'message'));
        }

        return new BookedParcel(
            consignmentId: $consignmentId,
            trackingCode: $consignmentId,
            status: $this->text($body, 'data.order_status'),
            deliveryCharge: $this->poisha($body, 'data.delivery_fee'),
            payload: $body,
        );
    }

    public function status(Shipment $shipment): CourierStatus
    {
        $body = $this->call('GET', '/aladdin/api/v1/orders/'.rawurlencode($shipment->consignment_id).'/info');
        $status = $this->text($body, 'data.order_status_slug') ?? $this->text($body, 'data.order_status') ?? 'unknown';

        return new CourierStatus($status, $this->state($status), $this->poisha($body, 'data.delivery_fee'));
    }

    /**
     * No filter gives the cities; `city_id` gives that city's zones; `zone_id`
     * gives that zone's areas.
     */
    public function areas(array $filters = []): array
    {
        if (isset($filters['zone_id'])) {
            $zone = (int) $filters['zone_id'];

            return $this->remember("areas:{$zone}", fn (): array => $this->pluck(
                $this->listIn($this->call('GET', "/aladdin/api/v1/zones/{$zone}/area-list")),
                ['id' => 'area_id', 'name' => 'area_name'],
            ));
        }

        if (isset($filters['city_id'])) {
            $city = (int) $filters['city_id'];

            return $this->remember("zones:{$city}", fn (): array => $this->pluck(
                $this->listIn($this->call('GET', "/aladdin/api/v1/cities/{$city}/zone-list")),
                ['id' => 'zone_id', 'name' => 'zone_name'],
            ));
        }

        return $this->remember('cities', fn (): array => $this->pluck(
            $this->listIn($this->call('GET', '/aladdin/api/v1/city-list')),
            ['id' => 'city_id', 'name' => 'city_name'],
        ));
    }

    public function stores(): array
    {
        return $this->pluck(
            $this->listIn($this->call('GET', '/aladdin/api/v1/stores')),
            ['id' => 'store_id', 'name' => 'store_name', 'address' => 'store_address'],
        );
    }

    /**
     * Signing in afresh is the check: it is the one request that proves all
     * four values at once.
     */
    public function check(): void
    {
        $this->signIn();
    }

    /**
     * A request with the stored token, signing in again once if Pathao has
     * stopped accepting it before its stated expiry.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function call(string $method, string $path, array $body = []): array
    {
        try {
            return $this->send($method, $path, $body);
        } catch (CourierRequestFailedException $exception) {
            if ($exception->courierStatus !== 401) {
                throw $exception;
            }

            Cache::forget($this->tokenKey());
            $this->token = null;

            return $this->send($method, $path, $body);
        }
    }

    protected function token(): string
    {
        if ($this->token !== null) {
            return $this->token;
        }

        $cached = Cache::get($this->tokenKey());

        if (is_string($cached)) {
            return $this->token = Crypt::decryptString($cached);
        }

        return $this->token = $this->signIn();
    }

    /**
     * Exchange the four sign-in values for an access token, and keep it -
     * encrypted, since anyone holding it can book parcels on the shop's
     * account - until shortly before Pathao says it expires.
     */
    protected function signIn(): string
    {
        $body = $this->read($this->request()->post($this->baseUrl().'/aladdin/api/v1/issue-token', [
            'client_id' => $this->account->credential('client_id'),
            'client_secret' => $this->account->credential('client_secret'),
            'username' => $this->account->credential('username'),
            'password' => $this->account->credential('password'),
            'grant_type' => 'password',
        ]), '/aladdin/api/v1/issue-token');

        $token = $this->text($body, 'access_token');

        if ($token === null) {
            throw new CourierRequestFailedException($this->courier(), 'it did not issue an access token.');
        }

        $lifetime = is_numeric($body['expires_in'] ?? null) ? (int) $body['expires_in'] : 3600;

        Cache::put($this->tokenKey(), Crypt::encryptString($token), now()->addSeconds(max(60, $lifetime - 600)));

        return $token;
    }

    /**
     * Changing any key, or switching between test and live, must not reuse a
     * token issued for the old ones.
     */
    protected function tokenKey(): string
    {
        return 'couriers:pathao:token:'.hash('sha256', json_encode([
            $this->account->is_sandbox,
            $this->account->credentials,
        ]) ?: '');
    }

    /**
     * Pathao's lists sit under `data.data`.
     *
     * @param  array<string, mixed>  $body
     */
    protected function listIn(array $body): mixed
    {
        return data_get($body, 'data.data', data_get($body, 'data'));
    }

    /**
     * Pathao's nineteen statuses, in the shop's words. "Return" and
     * "paid_return" are both a parcel coming back; "Payment_Invoice" comes
     * after delivery, when Pathao pays the cash out.
     */
    protected function state(string $status): ShipmentState
    {
        return match ($this->slug($status)) {
            'pending', 'order_created', 'order_updated', 'pickup_requested', 'assigned_for_pickup' => ShipmentState::Booked,
            'delivered', 'payment_invoice', 'paid' => ShipmentState::Delivered,
            'partial_delivery', 'partial_delivered' => ShipmentState::PartlyDelivered,
            'return', 'returned', 'paid_return' => ShipmentState::Returned,
            'pickup_cancelled', 'pickup_cancel', 'cancelled' => ShipmentState::Cancelled,
            default => ShipmentState::InTransit,
        };
    }
}
