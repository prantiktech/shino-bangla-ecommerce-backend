<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `mode=set` makes the stock exactly `quantity` (a stocktake); `mode=add`
     * changes it by `quantity`, which may be negative (damage, loss). The `note`
     * is required: it is what the stock history will say.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'mode' => ['required', Rule::in(['set', 'add'])],
            'quantity' => ['required', 'integer', 'min:-1000000', 'max:1000000', Rule::when($this->input('mode') === 'set', ['min:0'])],
            'note' => ['required', 'string', 'max:500'],
        ];
    }
}
