<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\ProductStatus;
use App\Services\Catalog\BulkProductEditor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * One change to up to 500 products:
     * - `status` with `status`
     * - `flag` with `flag` (featured, trending, new_arrival, best_seller) and `value` (true/false)
     * - `price` with `mode` (set, increase_percent, decrease_percent, increase_amount, decrease_amount)
     *   and `value` (poisha, or basis points for percentages: 1000 = 10%)
     * - `stock` with `mode` (set, add) and `value`
     * - `delete`
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['status', 'flag', 'price', 'stock', 'delete'])],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'status' => [Rule::requiredIf($this->input('action') === 'status'), Rule::enum(ProductStatus::class)],
            'flag' => [Rule::requiredIf($this->input('action') === 'flag'), Rule::in(array_keys(BulkProductEditor::FLAGS))],
            'mode' => [
                Rule::requiredIf(in_array($this->input('action'), ['price', 'stock'], true)),
                Rule::in($this->input('action') === 'stock'
                    ? ['set', 'add']
                    : ['set', 'increase_percent', 'decrease_percent', 'increase_amount', 'decrease_amount']),
            ],
            'value' => [
                Rule::requiredIf(in_array($this->input('action'), ['flag', 'price', 'stock'], true)),
                $this->input('action') === 'flag' ? 'boolean' : 'integer',
                Rule::when($this->input('action') === 'price', ['min:0', 'max:100000000000']),
                Rule::when($this->input('action') === 'stock', ['min:-1000000', 'max:1000000']),
                Rule::when(str_ends_with((string) $this->input('mode'), '_percent'), ['max:10000']),
            ],
        ];
    }
}
