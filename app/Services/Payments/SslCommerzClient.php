<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Services\Money\Money;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Talks to SSLCommerz.
 *
 * Deliberately thin: it builds the requests, sends them and hands back what
 * came in, with the store credentials stripped out of anything that might be
 * stored or logged. Deciding what an answer means belongs to
 * {@see PaymentConfirmationService}, not here.
 *
 * Sandbox and live differ only by host. Amounts go over the wire as taka with
 * two decimal places; everywhere inside the application they are poisha.
 */
class SslCommerzClient
{
    protected const string LIVE = 'https://securepay.sslcommerz.com';

    protected const string SANDBOX = 'https://sandbox.sslcommerz.com';

    /**
     * Ask the gateway for a payment session, and get back the page to send the
     * shopper to.
     *
     * @param  array{success: string, fail: string, cancel: string, ipn: string}  $urls
     * @return array<string, mixed>
     */
    public function createSession(Order $order, string $tranId, array $urls): array
    {
        $address = $order->shipping_address;

        return $this->post('/gwprocess/v4/api.php', [
            'total_amount' => Money::toDecimal($order->grand_total),
            'currency' => $order->currency,
            'tran_id' => $tranId,

            'success_url' => $urls['success'],
            'fail_url' => $urls['fail'],
            'cancel_url' => $urls['cancel'],
            'ipn_url' => $urls['ipn'],

            'cus_name' => $order->contact_name,
            'cus_email' => $order->contact_email ?? 'noreply@'.parse_url((string) config('app.url'), PHP_URL_HOST),
            'cus_phone' => $order->contact_phone,
            'cus_add1' => $this->line($address, 'line1'),
            'cus_city' => $this->line($address, 'district'),
            'cus_country' => 'Bangladesh',

            'shipping_method' => 'Courier',
            'num_of_item' => $order->items()->count(),
            'product_name' => 'Order '.$order->number,
            'product_category' => 'General',
            'product_profile' => 'general',

            'value_a' => $order->number,
        ]);
    }

    /**
     * Ask the gateway what really happened, by the `val_id` it gave us.
     *
     * This is the only answer worth trusting: what arrives on the browser
     * redirect is whatever the shopper's machine chose to send.
     *
     * @return array<string, mixed>
     */
    public function validate(string $valId): array
    {
        return $this->get('/validator/api/validationserverAPI.php', [
            'val_id' => $valId,
            'format' => 'json',
        ]);
    }

    /**
     * Send money back, by the bank transaction the payment produced.
     *
     * @return array<string, mixed>
     */
    public function refund(string $bankTranId, int $amount, string $reason): array
    {
        return $this->get('/validator/api/merchantTransIDvalidationAPI.php', [
            'bank_tran_id' => $bankTranId,
            'refund_amount' => Money::toDecimal($amount),
            'refund_remarks' => mb_substr($reason, 0, 255),
            'format' => 'json',
        ]);
    }

    /**
     * How a refund already asked for is getting on.
     *
     * @return array<string, mixed>
     */
    public function refundStatus(string $refundRefId): array
    {
        return $this->get('/validator/api/merchantTransIDvalidationAPI.php', [
            'refund_ref_id' => $refundRefId,
            'format' => 'json',
        ]);
    }

    /**
     * Whether the shop has been given credentials at all.
     */
    public function isConfigured(): bool
    {
        return is_string(config('services.sslcommerz.store_id'))
            && is_string(config('services.sslcommerz.store_password'));
    }

    public function baseUrl(): string
    {
        return config('services.sslcommerz.sandbox') ? self::SANDBOX : self::LIVE;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function post(string $path, array $payload): array
    {
        return $this->read($this->request()->asForm()->post($this->baseUrl().$path, $payload + $this->credentials()), $path);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    protected function get(string $path, array $query): array
    {
        return $this->read($this->request()->get($this->baseUrl().$path, $query + $this->credentials()), $path);
    }

    protected function request(): PendingRequest
    {
        return Http::timeout((int) config('services.sslcommerz.timeout'))
            ->connectTimeout(10)
            ->retry(2, 200, throw: false)
            ->acceptJson();
    }

    /**
     * @return array{store_id: string, store_passwd: string}
     */
    protected function credentials(): array
    {
        return [
            'store_id' => (string) config('services.sslcommerz.store_id'),
            'store_passwd' => (string) config('services.sslcommerz.store_password'),
        ];
    }

    /**
     * The gateway's answer as an array, or an empty one when it could not be
     * reached or did not answer in JSON.
     *
     * A failure here is never fatal on its own: the caller decides whether to
     * leave the payment as it was and let the IPN settle it later.
     *
     * @return array<string, mixed>
     */
    protected function read(Response $response, string $path): array
    {
        if ($response->failed()) {
            Log::warning('SSLCommerz request failed', ['path' => $path, 'status' => $response->status()]);

            return [];
        }

        $body = $response->json();

        return is_array($body) ? $body : [];
    }

    /**
     * @param  array<string, mixed>  $address
     */
    protected function line(array $address, string $key): string
    {
        $value = $address[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? mb_substr($value, 0, 100) : 'N/A';
    }
}
