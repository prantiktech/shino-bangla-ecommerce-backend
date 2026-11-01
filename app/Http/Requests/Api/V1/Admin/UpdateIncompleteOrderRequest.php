<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\IncompleteOrderStatus;
use App\Models\IncompleteOrder;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Recording a call: `contacted` once the customer has been rung (or `open`
 * to put it back), and an internal note of what they said. An empty note
 * clears it.
 *
 * `converted` is never set by hand - only the customer placing the order
 * does that - and a converted record's status no longer changes.
 */
class UpdateIncompleteOrderRequest extends FormRequest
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
        $record = $this->route('incompleteOrder');
        $converted = $record instanceof IncompleteOrder && $record->status === IncompleteOrderStatus::Converted;

        return [
            'status' => [$converted ? 'prohibited' : 'sometimes', Rule::in(array_map(
                static fn (IncompleteOrderStatus $status): string => $status->value,
                IncompleteOrderStatus::settable(),
            ))],
            'admin_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.prohibited' => 'This one has become an order, so its status no longer changes. The note still can.',
            'status.in' => 'The status can be set to open or contacted. It becomes converted when the customer places the order.',
        ];
    }
}
