<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\ShippingRateBasis;
use App\Enums\ShippingZoneType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreShippingZoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A zone covers districts (`location_ids`) and charges by one basis: a flat
     * rate, bands of weight in grams, or bands of order value in poisha. One zone
     * can be the default, used where an address matches no zone. Money in poisha.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['sometimes', Rule::enum(ShippingZoneType::class)],
            'rate_basis' => ['sometimes', Rule::enum(ShippingRateBasis::class)],
            'free_above' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'delivery_days_min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'delivery_days_max' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365', 'gte:delivery_days_min'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'location_ids' => ['sometimes', 'array', 'max:100'],
            'location_ids.*' => ['integer', 'distinct', Rule::exists('locations', 'id')],
            'rates' => ['required', 'array', 'min:1', 'max:50'],
            'rates.*.range_from' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'rates.*.range_to' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000', 'gte:rates.*.range_from'],
            'rates.*.charge' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'rates.*.per_extra_kg' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
        ];
    }
}
