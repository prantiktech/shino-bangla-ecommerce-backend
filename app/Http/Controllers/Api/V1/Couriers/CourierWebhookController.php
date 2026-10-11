<?php

namespace App\Http\Controllers\Api\V1\Couriers;

use App\Enums\CourierName;
use App\Http\Controllers\Controller;
use App\Jobs\SyncShipment;
use App\Models\CourierAccount;
use App\Models\Shipment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a courier's server says a parcel has moved.
 *
 * The address carries a secret made for each courier, shown on the courier
 * settings screen; a call without it is answered as if the address did not
 * exist. Even with it, nothing the courier sends is believed: only the
 * parcel's reference is read, and the courier's API is then asked directly
 * where that parcel is (see {@see \App\Services\Couriers\ShipmentTracker}).
 * That is the same rule the payment gateway's IPN follows, and for the same
 * reason - Pathao's own signature is one value shared by every merchant.
 */
class CourierWebhookController extends Controller
{
    /**
     * Pathao refuses to save a webhook address unless its test call is
     * answered with this header. It is Pathao's value, the same for everyone,
     * and proves nothing about either side.
     */
    protected const string PATHAO_HANDSHAKE = 'f3992ecc-59da-4cbe-a049-a13da2018d51';

    public function __invoke(Request $request, string $courier, string $secret): JsonResponse
    {
        $name = CourierName::from($courier);
        $account = CourierAccount::query()->where('courier', $name->value)->first();

        if ($account === null || ! hash_equals($account->webhook_secret, $secret)) {
            abort(Response::HTTP_NOT_FOUND);
        }

        $reference = $this->reference($name, $request);

        if ($reference !== null) {
            $shipment = Shipment::query()
                ->where('courier', $name->value)
                ->where('consignment_id', $reference)
                ->first();

            if ($shipment !== null && ! $shipment->state->isFinished()) {
                SyncShipment::dispatch($shipment);
            }
        }

        // Accepted whether or not the parcel is known: a refusal would only
        // make the courier send it again, and there is nothing to tell it.
        $response = response()->json(['message' => 'Accepted.'], Response::HTTP_ACCEPTED);

        if ($name === CourierName::Pathao) {
            $response->header('X-Pathao-Merchant-Webhook-Integration-Secret', self::PATHAO_HANDSHAKE);
        }

        return $response;
    }

    /**
     * The courier's reference for the parcel. RedX's webhook calls its
     * tracking id `tracking_number`, unlike the rest of its API.
     */
    protected function reference(CourierName $courier, Request $request): ?string
    {
        $value = match ($courier) {
            CourierName::Steadfast, CourierName::Pathao => $request->input('consignment_id'),
            CourierName::Redx => $request->input('tracking_number', $request->input('tracking_id')),
        };

        return is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, 64) : null;
    }
}
