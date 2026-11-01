<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Recording money spent: what for (`expense_category_id`, `description`),
 * how much (`amount`, in poisha) and when (`spent_on`, today or earlier).
 * How it was paid, a bill or receipt number and a note are optional.
 *
 * Courier charges for parcels booked through a courier are counted from the
 * booking already; entering them here too would count them twice.
 */
class StoreExpenseRequest extends FormRequest
{
    public const int MAX_AMOUNT = 100_000_000_000;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'expense_category_id' => [$required, 'integer', Rule::exists('expense_categories', 'id')->whereNull('deleted_at')],
            'amount' => [$required, 'integer', 'min:1', 'max:'.self::MAX_AMOUNT],
            'spent_on' => [$required, 'date_format:Y-m-d', 'before_or_equal:today'],
            'description' => [$required, 'string', 'max:255'],
            'paid_via' => ['sometimes', 'nullable', 'string', 'max:50'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'expense_category_id.exists' => 'Choose one of the expense categories.',
            'amount.min' => 'The amount must be more than zero. It is in poisha: ৳1 is 100.',
            'spent_on.before_or_equal' => 'An expense is entered once it has been spent, so the date cannot be in the future.',
        ];
    }
}
