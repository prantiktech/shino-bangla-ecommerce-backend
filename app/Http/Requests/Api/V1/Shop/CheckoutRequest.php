<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\V1\Shop\Concerns\ChecksOutAnOrder;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Placing the cart as an order. Signing in is required, so the address may be
 * one already in the address book.
 */
class CheckoutRequest extends FormRequest
{
    use ChecksOutAnOrder;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Give either `address_id` - one of the customer's saved addresses - or a
     * full `address`. `billing_address_id` or `billing_address` are optional;
     * left out, the delivery address is used for both.
     *
     * The coupon comes from the cart, not from here.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $saved = Rule::exists('addresses', 'id')->where('user_id', $this->user()?->id)->whereNull('deleted_at');
        $typed = ! $this->filled('address_id');

        return [
            'address_id' => ['required_without:address', 'integer', $saved],
            'billing_address_id' => ['sometimes', 'nullable', 'integer', $saved],
            ...$this->addressRules('address', required: $typed),
            ...$this->addressRules('billing_address', required: false),
            ...$this->paymentRules(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePhones(['address.phone', 'billing_address.phone']);
    }
}
