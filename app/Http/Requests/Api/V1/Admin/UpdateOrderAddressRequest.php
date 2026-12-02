<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Http\Requests\Api\V1\Shop\Concerns\ChecksOutAnOrder;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Where an order goes now: the receiver's name and mobile number and the
 * whole address, sent in full - what is sent replaces what was there.
 *
 * `keep_delivery_charge` keeps the charge as it is even when the new district
 * is in another delivery zone, for a charge staff agreed with the customer.
 */
class UpdateOrderAddressRequest extends FormRequest
{
    use ChecksOutAnOrder;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', new ContactIdentifier(phoneOnly: true)],

            'address' => ['required', 'array'],
            'address.line1' => ['required', 'string', 'max:255'],
            'address.line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.area' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.district_id' => ['required', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'address.postcode' => ['sometimes', 'nullable', 'string', 'max:16'],

            'keep_delivery_charge' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'address.line1.required' => 'Enter the delivery address.',
            'address.district_id.required' => 'Choose the district, which sets the delivery charge.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePhones(['phone']);
    }

    /**
     * The address parts, as the order keeps them.
     *
     * @return array<string, mixed>
     */
    public function address(): array
    {
        $address = $this->validated('address');

        return [
            'line1' => $address['line1'],
            'line2' => $address['line2'] ?? null,
            'area' => $address['area'] ?? null,
            'district_id' => (int) $address['district_id'],
            'postcode' => $address['postcode'] ?? null,
        ];
    }
}
