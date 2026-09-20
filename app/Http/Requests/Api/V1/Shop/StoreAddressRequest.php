<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Rules\ContactIdentifier;
use App\Services\Auth\IdentifierNormalizer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `district_id` is what delivery charges are worked out from; get the list
     * from `GET /locations?parent_id={division}`.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'label' => ['sometimes', 'nullable', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', new ContactIdentifier],
            'division_id' => ['sometimes', 'nullable', 'integer', Rule::exists('locations', 'id')->where('level', 'division')],
            'district_id' => ['required', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'area' => ['sometimes', 'nullable', 'string', 'max:255'],
            'line1' => ['required', 'string', 'max:255'],
            'line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postcode' => ['sometimes', 'nullable', 'string', 'max:16'],
            'is_default_shipping' => ['sometimes', 'boolean'],
            'is_default_billing' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The phone number is stored the same way an account's is, so a delivery
     * number and a sign-in number are comparable.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('phone'))) {
            $identifier = app(IdentifierNormalizer::class)->normalize($this->input('phone'));

            if ($identifier !== null && ! $identifier->isEmail()) {
                $this->merge(['phone' => $identifier->value]);
            }
        }
    }
}
