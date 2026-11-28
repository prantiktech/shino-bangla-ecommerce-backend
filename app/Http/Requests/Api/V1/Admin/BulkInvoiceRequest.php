<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkInvoiceRequest extends FormRequest
{
    /**
     * The most orders one PDF may hold.
     */
    public const MAX_ORDERS = 100;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * `ids` arrives as one comma-separated query value (`?ids=12,15,18`), the
     * form a link or the frontend's download proxy can send; `ids[]=12&ids[]=15`
     * is accepted too. Either way it is validated as a list.
     */
    protected function prepareForValidation(): void
    {
        $ids = $this->query('ids', $this->input('ids'));

        if (is_string($ids)) {
            $this->merge([
                'ids' => array_values(array_filter(
                    array_map('trim', explode(',', $ids)),
                    static fn (string $id): bool => $id !== '',
                )),
            ]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_ORDERS],
            'ids.*' => ['integer', 'distinct', Rule::exists('orders', 'id')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ids.required' => 'Select at least one order.',
            'ids.max' => 'Print at most '.self::MAX_ORDERS.' orders at a time.',
            'ids.*.integer' => 'Each order id must be a number.',
            'ids.*.distinct' => 'An order is listed more than once.',
            'ids.*.exists' => 'Order :input does not exist.',
        ];
    }

    /**
     * The order ids, in the order they were sent.
     *
     * @return list<int>
     */
    public function orderIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->validated('ids');

        return array_map(intval(...), $ids);
    }
}
