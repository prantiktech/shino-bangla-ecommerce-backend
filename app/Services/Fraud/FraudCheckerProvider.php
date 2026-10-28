<?php

namespace App\Services\Fraud;

use App\Exceptions\FraudCheckUnavailableException;
use App\Models\FraudCheckAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * FraudChecker (fraudchecker.link): one GET to the API URL the owner entered,
 * with the API key and the number in the query string, answering how the
 * number's parcels went with each courier:
 *
 *     {"mobile_number": "01712345678", "total_parcels": 8, "total_delivered": 7,
 *      "total_cancel": 1, "apis": {"Steadfast": {"courier_name": "Steadfast",
 *      "total_parcels": 8, "total_delivered_parcels": 7, "total_cancelled_parcels": 1}}}
 *
 * The answer carries no success flag, delivery rate or risk wording, so a
 * report is any successful answer with a parcel count, the rate is worked out
 * here, and `risk` stays null. Its "cancelled" parcels are ones the courier
 * carried and brought back - what the rest of the API calls returned.
 *
 * The key travels in the URL, so neither the URL nor the client's exception
 * message is ever logged or repeated in an error.
 */
class FraudCheckerProvider implements FraudCheckProvider
{
    public function __construct(protected FraudCheckAccount $account) {}

    public function name(): string
    {
        return $this->account->provider->label();
    }

    public function check(string $phone): array
    {
        $body = $this->ask($this->localNumber($phone));

        $total = $this->count($body['total_parcels'] ?? null);
        $delivered = $this->count($body['total_delivered'] ?? null);

        $couriers = [];

        foreach (is_array($body['apis'] ?? null) ? $body['apis'] : [] as $key => $figures) {
            if (! is_array($figures)) {
                continue;
            }

            $name = $figures['courier_name'] ?? null;

            $couriers[] = [
                'name' => is_string($name) && $name !== '' ? $name : (string) $key,
                'total' => $this->count($figures['total_parcels'] ?? null),
                'delivered' => $this->count($figures['total_delivered_parcels'] ?? null),
                'returned' => $this->count($figures['total_cancelled_parcels'] ?? null),
            ];
        }

        return [
            'total' => $total,
            'delivered' => $delivered,
            'returned' => $this->count($body['total_cancel'] ?? null),
            'success_rate' => $total > 0 ? (int) round($delivered / $total * 100) : null,
            'risk' => null,
            'couriers' => $couriers,
        ];
    }

    /**
     * @return array<mixed>
     */
    protected function ask(string $number): array
    {
        try {
            $response = Http::timeout((int) config('fraud.timeout'))
                ->connectTimeout(5)
                ->acceptJson()
                ->get((string) $this->account->credential('api_url'), [
                    'api_key' => $this->account->credential('api_key'),
                    'phone' => $number,
                ]);
        } catch (ConnectionException) {
            Log::warning('Fraud-check provider could not be reached', ['provider' => $this->account->provider->value]);

            throw new FraudCheckUnavailableException("{$this->name()} did not answer. Try again in a minute.");
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];

        if ($response->failed() || ($body['success'] ?? null) === false || ! is_numeric($body['total_parcels'] ?? null)) {
            Log::warning('Fraud-check provider refused a lookup', [
                'provider' => $this->account->provider->value,
                'status' => $response->status(),
            ]);

            throw new FraudCheckUnavailableException($this->reason($body, $response->status()));
        }

        return $body;
    }

    /**
     * @param  array<mixed>  $body
     */
    protected function reason(array $body, int $status): string
    {
        if ($status === 401 || $status === 403) {
            return "{$this->name()} did not accept the API key. Check it under Fraud check settings.";
        }

        $message = $body['message'] ?? null;

        return is_string($message) && $message !== ''
            ? "{$this->name()}: {$message}"
            : "{$this->name()} could not check this number right now.";
    }

    /**
     * The number as the service wants it: 01XXXXXXXXX.
     */
    protected function localNumber(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '880')) {
            $digits = substr($digits, 2);
        }

        if (preg_match('/^01\d{9}$/', $digits) !== 1) {
            throw new FraudCheckUnavailableException('Only Bangladeshi mobile numbers can be checked.');
        }

        return $digits;
    }

    protected function count(mixed $value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }
}
