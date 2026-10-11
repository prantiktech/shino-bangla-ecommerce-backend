<?php

namespace App\Services\Couriers;

use App\Enums\CourierName;
use App\Enums\ShipmentState;
use App\Exceptions\CourierRequestFailedException;
use App\Models\Shipment;

/**
 * Steadfast (the Packzy merchant API).
 *
 * The simplest of the three: two keys in headers, the address sent as written,
 * and no test server - every booking is a real parcel. The order number is
 * sent as the invoice, which Steadfast refuses to accept twice, so a booking
 * retried after a timeout cannot become two parcels.
 */
class SteadfastClient extends HttpCourierClient
{
    protected function courier(): CourierName
    {
        return CourierName::Steadfast;
    }

    protected function baseUrl(): string
    {
        return 'https://portal.packzy.com/api/v1';
    }

    protected function authHeaders(): array
    {
        return [
            'Api-Key' => (string) $this->account->credential('api_key'),
            'Secret-Key' => (string) $this->account->credential('secret_key'),
        ];
    }

    public function book(ParcelRequest $parcel): BookedParcel
    {
        $order = $parcel->order;

        $body = $this->send('POST', '/create_order', array_filter([
            'invoice' => $order->number,
            'recipient_name' => $this->recipientName($order),
            'recipient_phone' => $this->recipientPhone($order),
            'recipient_email' => $order->contact_email,
            'recipient_address' => $this->address($order),
            'cod_amount' => $this->taka($parcel->codAmount),
            'note' => $parcel->note,
            'item_description' => $this->description($order),
        ], static fn (mixed $value): bool => $value !== null));

        $consignmentId = $this->text($body, 'consignment.consignment_id');

        if ($consignmentId === null) {
            throw new CourierRequestFailedException($this->courier(), $this->text($body, 'message'));
        }

        return new BookedParcel(
            consignmentId: $consignmentId,
            trackingCode: $this->text($body, 'consignment.tracking_code'),
            status: $this->text($body, 'consignment.status'),
            deliveryCharge: null,
            payload: $body,
        );
    }

    public function status(Shipment $shipment): CourierStatus
    {
        $body = $this->send('GET', '/status_by_cid/'.rawurlencode($shipment->consignment_id));
        $status = $this->text($body, 'delivery_status') ?? 'unknown';

        return new CourierStatus($status, $this->state($status));
    }

    /**
     * Steadfast has no place lists: it reads the address as written.
     */
    public function areas(array $filters = []): array
    {
        return [];
    }

    public function stores(): array
    {
        return [];
    }

    public function check(): void
    {
        $this->send('GET', '/get_balance');
    }

    /**
     * Only a confirmed outcome finishes a parcel. The "approval pending" states
     * are a rider's report that Steadfast has not checked yet, and money and
     * stock must not move on a report. "cancelled" means the parcel was not
     * delivered and is coming back.
     */
    protected function state(string $status): ShipmentState
    {
        return match ($this->slug($status)) {
            'in_review' => ShipmentState::Booked,
            'delivered' => ShipmentState::Delivered,
            'partial_delivered' => ShipmentState::PartlyDelivered,
            'cancelled' => ShipmentState::Returned,
            default => ShipmentState::InTransit,
        };
    }

    /**
     * Steadfast answers 200 with `status: 400` inside when it refuses.
     */
    protected function refused(array $body): bool
    {
        $status = $body['status'] ?? 200;

        return is_numeric($status) && (int) $status >= 400;
    }
}
