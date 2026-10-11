<?php

namespace App\Services\Couriers;

use App\Enums\CourierName;
use App\Exceptions\CourierRequestFailedException;
use App\Models\CourierAccount;
use App\Models\Order;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * What the three courier APIs have in common: JSON over HTTPS, a test server
 * and a live one, and error answers that say what was wrong in a `message`.
 *
 * A failed request always becomes {@see CourierRequestFailedException}, with
 * the courier's own explanation when it gave one. The keys are never logged
 * and never repeated in an error.
 */
abstract class HttpCourierClient implements CourierClient
{
    public function __construct(protected CourierAccount $account) {}

    abstract protected function courier(): CourierName;

    public function isSandbox(): bool
    {
        return $this->account->is_sandbox && $this->courier()->supportsSandbox();
    }

    abstract protected function baseUrl(): string;

    /**
     * Headers that prove who is asking.
     *
     * @return array<string, string>
     */
    abstract protected function authHeaders(): array;

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    protected function send(string $method, string $path, array $body = [], array $query = []): array
    {
        try {
            $response = $this->request()
                ->withHeaders($this->authHeaders())
                ->send($method, $this->baseUrl().$path, array_filter([
                    'json' => $body === [] ? null : $body,
                    'query' => $query === [] ? null : $query,
                ]));
        } catch (ConnectionException) {
            Log::warning('Courier could not be reached', ['courier' => $this->courier()->value, 'path' => $path]);

            throw new CourierRequestFailedException($this->courier());
        }

        return $this->read($response, $path);
    }

    protected function request(): PendingRequest
    {
        return Http::timeout((int) config('couriers.timeout'))
            ->connectTimeout(10)
            ->acceptJson()
            ->asJson();
    }

    /**
     * @return array<string, mixed>
     */
    protected function read(Response $response, string $path): array
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];

        if ($response->failed() || $this->refused($body)) {
            Log::warning('Courier refused a request', [
                'courier' => $this->courier()->value,
                'path' => $path,
                'status' => $response->status(),
            ]);

            throw new CourierRequestFailedException($this->courier(), $this->reason($body, $response->status()), $response->status());
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * Some couriers answer 200 and say inside the body that it failed.
     *
     * @param  array<mixed>  $body
     */
    protected function refused(array $body): bool
    {
        return false;
    }

    /**
     * The courier's explanation, as one line a member of staff can act on.
     *
     * @param  array<mixed>  $body
     */
    protected function reason(array $body, int $status): ?string
    {
        if ($status === 401 || $status === 403) {
            return 'the keys were not accepted. Check them under Couriers.';
        }

        $errors = $body['errors'] ?? null;

        if (is_array($errors) && $errors !== []) {
            $first = array_values($errors)[0];
            $first = is_array($first) ? ($first[0] ?? null) : $first;

            if (is_string($first)) {
                return $first;
            }
        }

        $message = $body['message'] ?? null;

        return is_string($message) ? $message : null;
    }

    /**
     * A courier's list, fetched once and kept for a while: the shipping screen
     * asks for it every time someone opens the area picker.
     *
     * @param  Closure(): list<array<string, mixed>>  $fetch
     * @return list<array<string, mixed>>
     */
    protected function remember(string $name, Closure $fetch): array
    {
        $key = implode(':', ['couriers', $this->courier()->value, $this->account->is_sandbox ? 'sandbox' : 'live', $name]);

        /** @var list<array<string, mixed>> */
        return Cache::remember($key, now()->addHours((int) config('couriers.lookup_cache_hours')), $fetch);
    }

    /**
     * A Bangladeshi mobile number as couriers want it: 01XXXXXXXXX.
     */
    protected function phone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        return str_starts_with($digits, '880') ? substr($digits, 2) : $digits;
    }

    /**
     * Poisha as whole taka, which is all a rider can collect.
     */
    protected function taka(int $poisha): int
    {
        return intdiv($poisha + 50, 100);
    }

    /**
     * The delivery address on one line, as couriers print it on the label.
     */
    protected function address(Order $order, int $limit = 250): string
    {
        $address = $order->shipping_address;

        $parts = array_filter(array_map(
            static fn (string $key): string => is_scalar($address[$key] ?? null) ? trim((string) $address[$key]) : '',
            ['line1', 'line2', 'area', 'district', 'postcode'],
        ));

        return mb_substr(implode(', ', array_unique($parts)), 0, $limit);
    }

    protected function recipientName(Order $order): string
    {
        $name = $order->shipping_address['name'] ?? null;

        return mb_substr(is_string($name) && trim($name) !== '' ? $name : $order->contact_name, 0, 100);
    }

    protected function recipientPhone(Order $order): string
    {
        $phone = $order->shipping_address['phone'] ?? null;

        return $this->phone(is_string($phone) && trim($phone) !== '' ? $phone : $order->contact_phone);
    }

    /**
     * What is in the parcel, for the label.
     */
    protected function description(Order $order): string
    {
        return mb_substr($order->items
            ->map(static fn ($item): string => "{$item->quantity} x {$item->product_name}")
            ->implode(', '), 0, 250);
    }

    /**
     * The value at `$path` in a decoded answer, as a string, or null.
     *
     * @param  array<mixed>  $body
     */
    protected function text(array $body, string $path): ?string
    {
        $value = data_get($body, $path);

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    /**
     * Taka in a decoded answer, as poisha.
     *
     * @param  array<mixed>  $body
     */
    protected function poisha(array $body, string $path): ?int
    {
        $value = data_get($body, $path);

        return is_numeric($value) ? (int) round(((float) $value) * 100) : null;
    }

    /**
     * A courier's list, reduced to the fields the shipping screen shows.
     *
     * @param  array<string, string>  $fields  ours => theirs
     * @return list<array<string, mixed>>
     */
    protected function pluck(mixed $rows, array $fields): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $list = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! is_numeric($row[$fields['id']] ?? null)) {
                continue;
            }

            $item = [];

            foreach ($fields as $ours => $theirs) {
                $value = $row[$theirs] ?? null;
                $item[$ours] = $ours === 'id' ? (int) $value : (is_scalar($value) ? (string) $value : null);
            }

            $list[] = $item;
        }

        return $list;
    }

    /**
     * The courier's status word, made comparable: "Partial_Delivery",
     * "partial-delivery" and "Partial Delivery" all become "partial_delivery".
     */
    protected function slug(string $status): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($status)), '_');
    }
}
