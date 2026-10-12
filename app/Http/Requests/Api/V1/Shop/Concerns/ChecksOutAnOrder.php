<?php

namespace App\Http\Requests\Api\V1\Shop\Concerns;

use App\Enums\PaymentMethod;
use App\Rules\ContactIdentifier;
use App\Services\Auth\IdentifierNormalizer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * The parts of a checkout that cart checkout and Buy Now share: where it goes,
 * who to ring about it, and how it is paid for.
 */
trait ChecksOutAnOrder
{
    /**
     * Delivery and billing address rules, under `$prefix`.
     *
     * Only `district_id` is checked against the locations table, because it is
     * what the delivery charge is worked out from; the rest is free text, so a
     * village with no postcode is not an obstacle to ordering.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function addressRules(string $prefix, bool $required): array
    {
        // When the address itself is optional, its parts are still required
        // as soon as one of them is sent: half an address is no address.
        $gate = $required ? 'required' : 'required_with:'.$prefix;

        return [
            $prefix => [$required ? 'required' : 'sometimes', 'array'],
            $prefix.'.name' => [$gate, 'string', 'max:255'],
            $prefix.'.phone' => [$gate, 'string', new ContactIdentifier(phoneOnly: true)],
            $prefix.'.line1' => [$gate, 'string', 'max:255'],
            $prefix.'.line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            $prefix.'.area' => ['sometimes', 'nullable', 'string', 'max:255'],
            $prefix.'.district_id' => [$gate, 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            $prefix.'.postcode' => ['sometimes', 'nullable', 'string', 'max:16'],
        ];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function paymentRules(): array
    {
        return [
            'payment_method' => ['required', new Enum(PaymentMethod::class)],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],

            // The shopper's own address, as the frontend saw it - it renders on
            // its own server, so the address this API sees may be that server.
            'customer_ip' => ['sometimes', 'nullable', 'ip'],

            // The code sent to the order's mobile number, when the shop asks
            // for one (`order_phone_verification`).
            'phone_code' => ['sometimes', 'nullable', 'string', 'digits:6'],
        ];
    }

    /**
     * Phone numbers are normalised before validation, so the number on an
     * order is comparable with the one on an account - that comparison is what
     * later joins a guest order to the customer who placed it.
     *
     * @param  list<string>  $fields
     */
    protected function normalizePhones(array $fields): void
    {
        $normalizer = app(IdentifierNormalizer::class);

        $input = $this->all();

        foreach ($fields as $field) {
            $value = data_get($input, $field);

            if (! is_string($value)) {
                continue;
            }

            $identifier = $normalizer->normalize($value);

            if ($identifier !== null && ! $identifier->isEmail()) {
                data_set($input, $field, $identifier->value);
            }
        }

        $this->replace($input);
    }
}
