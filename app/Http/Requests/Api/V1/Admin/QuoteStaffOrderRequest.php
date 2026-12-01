<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Pricing an order staff are entering, as it changes: the products, and
 * whatever of the customer is known so far - the mobile number or email finds
 * their account, the district sets the delivery charge.
 *
 * The phone and email are not checked for format here: they are looked up as
 * typed, half-typed included, and only checked when the order is placed.
 */
class QuoteStaffOrderRequest extends FormRequest
{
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
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:variant_id,quantity'],
            'items.*.variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'string', 'max:255'],
            'district_id' => ['sometimes', 'nullable', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'shipping_charge' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('coupon_code'))) {
            $this->merge(['coupon_code' => mb_strtoupper(trim($this->string('coupon_code')->toString()))]);
        }
    }
}
