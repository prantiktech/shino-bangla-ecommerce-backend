<?php

namespace App\Services\Payments;

use App\Models\Order;

/**
 * The addresses either side of a payment: where the gateway sends the shopper
 * back to on this API, and where this API sends them on in the frontend.
 *
 * The gateway returns the shopper to the API rather than straight to the
 * frontend, because what the browser carries back cannot be trusted - the
 * order is confirmed only after the gateway's validation API has been asked.
 * Once that is settled, the shopper is redirected on to the shop's own page.
 */
class PaymentUrls
{
    /**
     * @return array{success: string, fail: string, cancel: string, ipn: string}
     */
    public function forGateway(): array
    {
        return [
            'success' => route('api.v1.payments.sslcommerz.success'),
            'fail' => route('api.v1.payments.sslcommerz.fail'),
            'cancel' => route('api.v1.payments.sslcommerz.cancel'),
            'ipn' => route('api.v1.payments.sslcommerz.ipn'),
        ];
    }

    /**
     * Where the shopper lands in the frontend afterwards.
     *
     * `status` says what happened; the page shows the order either way, so a
     * shopper whose payment failed is not left on a dead end.
     */
    public function frontend(?Order $order, string $status): string
    {
        $query = http_build_query(array_filter([
            'status' => $status,
            'order' => $order?->number,
        ]));

        return config('app.frontend_url').'/checkout/payment?'.$query;
    }
}
