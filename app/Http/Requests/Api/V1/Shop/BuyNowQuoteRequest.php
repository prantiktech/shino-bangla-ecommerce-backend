<?php

namespace App\Http\Requests\Api\V1\Shop;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What one item would come to, for the Buy Now panel. No account needed.
 */
class BuyNowQuoteRequest extends FormRequest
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
            'variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'quantity' => ['required', 'integer', 'min:1', 'max:10000'],
            'district_id' => ['sometimes', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('coupon_code'))) {
            $this->merge(['coupon_code' => mb_strtoupper(trim($this->string('coupon_code')->toString()))]);
        }
    }
}
