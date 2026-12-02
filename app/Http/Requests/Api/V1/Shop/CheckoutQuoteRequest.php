<?php

namespace App\Http\Requests\Api\V1\Shop;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What the cart would come to if it were ordered now: the same figures the
 * order will be written with, so the checkout page and the order agree.
 */
class CheckoutQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Either `address_id` or `district_id` fixes the delivery charge; without
     * one, the quote comes back with no delivery line. Visitors have no saved
     * addresses, so they send `district_id`.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'address_id' => $this->user() === null ? ['prohibited'] : [
                'sometimes',
                'integer',
                Rule::exists('addresses', 'id')->where('user_id', $this->user()->id)->whereNull('deleted_at'),
            ],
            'district_id' => ['sometimes', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
        ];
    }
}
