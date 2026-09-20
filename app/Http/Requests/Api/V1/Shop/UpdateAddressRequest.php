<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Rules\ContactIdentifier;
use App\Services\Auth\IdentifierNormalizer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Send only what changes.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'label' => ['sometimes', 'nullable', 'string', 'max:32'],
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'string', new ContactIdentifier],
            'division_id' => ['sometimes', 'nullable', 'integer', Rule::exists('locations', 'id')->where('level', 'division')],
            'district_id' => ['sometimes', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'area' => ['sometimes', 'nullable', 'string', 'max:255'],
            'line1' => ['sometimes', 'string', 'max:255'],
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
