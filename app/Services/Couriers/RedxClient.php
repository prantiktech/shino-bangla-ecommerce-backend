<?php

namespace App\Services\Couriers;

use App\Enums\CourierName;
use App\Enums\ShipmentState;
use App\Exceptions\CourierRequestFailedException;
use App\Models\Shipment;

/**
 * RedX (its open API).
 *
 * One access token, sent in RedX's own `API-ACCESS-TOKEN` header rather than
 * the usual `Authorization`. A parcel goes to a delivery area picked from
 * RedX's list, sent both by id and by name; weight is in grams and the cash to
 * collect is sent as text, both as RedX asks.
 */
class RedxClient extends HttpCourierClient
{
    protected function courier(): CourierName
    {
        return CourierName::Redx;
    }

    protected function baseUrl(): string
    {
        return $this->account->is_sandbox
            ? 'https://sandbox.redx.com.bd/v1.0.0-beta'
            : 'https://openapi.redx.com.bd/v1.0.0-beta';
    }

    protected function authHeaders(): array
    {
        return ['API-ACCESS-TOKEN' => 'Bearer '.$this->account->credential('access_token')];
    }

    public function book(ParcelRequest $parcel): BookedParcel
    {
        $order = $parcel->order;
        $store = $this->account->option('pickup_store_id');

        $body = $this->send('POST', '/parcel', array_filter([
            'customer_name' => $this->recipientName($order),
            'customer_phone' => $this->recipientPhone($order),
            'delivery_area' => $parcel->area['area_name'] ?? null,
            'delivery_area_id' => $parcel->area['area_id'] ?? null,
            'customer_address' => $this->address($order),
            'merchant_invoice_id' => $order->number,
            'cash_collection_amount' => (string) $this->taka($parcel->codAmount),
            'parcel_weight' => max(1, $parcel->weightGrams),
            'instruction' => $parcel->note,
            'value' => $this->taka($order->grand_total),
            'pickup_store_id' => is_numeric($store) ? (int) $store : null,
        ], static fn (mixed $value): bool => $value !== null));

        $trackingId = $this->text($body, 'tracking_id');

        if ($trackingId === null) {
            throw new CourierRequestFailedException($this->courier(), $this->text($body, 'message'));
        }

        return new BookedParcel(
            consignmentId: $trackingId,
            trackingCode: $trackingId,
            status: 'pickup-pending',
            deliveryCharge: null,
            payload: $body,
        );
    }

    public function status(Shipment $shipment): CourierStatus
    {
        $body = $this->send('GET', '/parcel/info/'.rawurlencode($shipment->consignment_id));
        $status = $this->text($body, 'parcel.status') ?? 'unknown';

        return new CourierStatus($status, $this->state($status), $this->poisha($body, 'parcel.charge'));
    }

    /**
     * RedX's delivery areas: one list of about a thousand. `q` narrows it by
     * name or post code, so the picker can search as staff type.
     */
    public function areas(array $filters = []): array
    {
        $areas = $this->remember('areas', fn (): array => $this->pluck(
            $this->send('GET', '/areas')['areas'] ?? [],
            ['id' => 'id', 'name' => 'name', 'post_code' => 'post_code', 'district' => 'district_name'],
        ));

        $term = mb_strtolower(trim((string) ($filters['q'] ?? '')));

        if ($term === '') {
            return $areas;
        }

        return array_values(array_filter($areas, static fn (array $area): bool => str_contains(
            mb_strtolower(implode(' ', array_filter([$area['name'] ?? null, $area['post_code'] ?? null, $area['district'] ?? null], 'is_string'))),
            $term,
        )));
    }

    public function stores(): array
    {
        return $this->pluck(
            $this->send('GET', '/pickup/stores')['pickup_stores'] ?? [],
            ['id' => 'id', 'name' => 'name', 'address' => 'address'],
        );
    }

    public function check(): void
    {
        $this->send('GET', '/pickup/stores');
    }

    /**
     * "paid" comes after "delivered", once RedX has paid the cash out.
     * "agent-returning" is still on the road; only "returned" is back.
     */
    protected function state(string $status): ShipmentState
    {
        return match ($this->slug($status)) {
            'pickup_pending' => ShipmentState::Booked,
            'delivered', 'paid' => ShipmentState::Delivered,
            'returned' => ShipmentState::Returned,
            'cancelled' => ShipmentState::Cancelled,
            default => ShipmentState::InTransit,
        };
    }
}
