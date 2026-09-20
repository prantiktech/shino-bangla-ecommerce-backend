<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\V1\Shop\Concerns\ChecksOutAnOrder;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Buying one item straight from its product page, with or without an account.
 *
 * A visitor needs no account, but must give a **mobile number**: it is how the
 * shop confirms the order, how the order is tracked, and how it is joined to
 * an account later if they make one.
 */
class BuyNowRequest extends FormRequest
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
        $signedIn = $this->user() !== null;

        return [
            'variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'quantity' => ['required', 'integer', 'min:1', 'max:10000'],

            'name' => [$signedIn ? 'sometimes' : 'required', 'string', 'max:255'],
            'phone' => [$signedIn ? 'sometimes' : 'required', 'string', new ContactIdentifier(phoneOnly: true)],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:255'],

            'address_id' => [
                $signedIn ? 'sometimes' : 'prohibited',
                'integer',
                Rule::exists('addresses', 'id')->where('user_id', $this->user()?->id)->whereNull('deleted_at'),
            ],
            ...$this->addressRules('address', required: ! $this->filled('address_id')),
            ...$this->addressRules('billing_address', required: false),

            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            ...$this->paymentRules(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePhones(['phone', 'address.phone', 'billing_address.phone']);

        if (is_string($this->input('coupon_code'))) {
            $this->merge(['coupon_code' => mb_strtoupper(trim($this->string('coupon_code')->toString()))]);
        }
    }
}
