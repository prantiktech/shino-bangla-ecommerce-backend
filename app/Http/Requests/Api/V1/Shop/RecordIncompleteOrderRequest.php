<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Enums\OrderSource;
use App\Http\Requests\Api\V1\Shop\Concerns\ChecksOutAnOrder;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What a customer has in their cart or Buy Now form before they order.
 *
 * Who they are comes from the bearer token, never from the body: a signed-in
 * customer sends only the products, and anything they have typed. A visitor
 * must give a mobile number - it is who staff will ring - and may give the
 * rest of the form as far as they have got. Every detail is optional
 * otherwise, because the point is to catch a form that was never finished.
 *
 * `items` is everything they have now, replacing what was sent before; an
 * empty list means they emptied it.
 */
class RecordIncompleteOrderRequest extends FormRequest
{
    use ChecksOutAnOrder;

    /**
     * The address fields, and the column each is kept in.
     */
    protected const array ADDRESS = [
        'line1' => 'address_line1',
        'line2' => 'address_line2',
        'area' => 'area',
        'district_id' => 'district_id',
        'postcode' => 'postcode',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $signedIn = $this->user() !== null;

        return [
            'source' => ['required', Rule::enum(OrderSource::class)->only([OrderSource::Cart, OrderSource::BuyNow])],

            'items' => ['present', 'array', 'max:50'],
            'items.*' => ['array:variant_id,quantity'],
            'items.*.variant_id' => ['required', 'integer', 'distinct', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],

            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => [$signedIn ? 'sometimes' : 'required', ...($signedIn ? ['nullable'] : []), 'string', new ContactIdentifier(phoneOnly: true)],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:255'],

            'address' => ['sometimes', 'nullable', 'array'],
            'address.line1' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.area' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.district_id' => ['sometimes', 'nullable', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'address.postcode' => ['sometimes', 'nullable', 'string', 'max:16'],

            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.required' => 'A mobile number is needed, so the shop can reach you about your order.',
        ];
    }

    public function source(): OrderSource
    {
        return OrderSource::from($this->string('source')->toString());
    }

    /**
     * The products, as the service takes them.
     *
     * @return list<array{variant_id: int, quantity: int}>
     */
    public function items(): array
    {
        /** @var list<array{variant_id: int|string, quantity: int|string}> $items */
        $items = $this->validated('items');

        return array_map(static fn (array $item): array => [
            'variant_id' => (int) $item['variant_id'],
            'quantity' => (int) $item['quantity'],
        ], $items);
    }

    /**
     * What the customer typed, keyed by column. Only what was sent, so a
     * field the frontend left out keeps the value it had.
     *
     * @return array<string, mixed>
     */
    public function details(): array
    {
        /** @var array<string, mixed> $data */
        $data = $this->validated();

        $details = array_intersect_key($data, array_flip(['name', 'phone', 'email', 'note']));

        $address = is_array($data['address'] ?? null) ? $data['address'] : [];

        foreach (self::ADDRESS as $field => $column) {
            if (array_key_exists($field, $address)) {
                $details[$column] = $address[$field];
            }
        }

        return $details;
    }

    public function phone(): ?string
    {
        return $this->filled('phone') ? $this->string('phone')->toString() : null;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePhones(['phone']);
    }
}
