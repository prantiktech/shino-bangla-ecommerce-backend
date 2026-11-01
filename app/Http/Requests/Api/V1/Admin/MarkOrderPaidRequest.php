<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\PaymentStatus;
use App\Models\Order;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Setting whether an order is paid - recording cash handed over or a bank
 * transfer that has landed, or taking that back when it was recorded by
 * mistake. Leaving `payment_status` out means paid. The note goes in the
 * activity log with the change.
 *
 * `partially_paid` needs `amount`: everything received so far, in poisha -
 * more than 0 and less than the order's total (all of it is simply `paid`).
 * Sending it again with a new amount corrects or tops up what was recorded.
 */
class MarkOrderPaidRequest extends FormRequest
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
        $order = $this->route('order');
        $total = $order instanceof Order ? $order->grand_total : 0;

        return [
            'payment_status' => ['sometimes', Rule::in([
                PaymentStatus::Paid->value,
                PaymentStatus::Unpaid->value,
                PaymentStatus::PartiallyPaid->value,
            ])],
            'amount' => [
                Rule::requiredIf($this->input('payment_status') === PaymentStatus::PartiallyPaid->value),
                Rule::prohibitedIf($this->input('payment_status') !== PaymentStatus::PartiallyPaid->value),
                'integer',
                'min:1',
                'max:'.max(0, $total - 1),
            ],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.required' => 'Enter how much has been paid so far.',
            'amount.prohibited' => 'An amount is only sent with a partial payment.',
            'amount.max' => 'A partial payment must be less than the order total. If all of it has been paid, mark the order paid.',
        ];
    }

    /**
     * The amount paid so far, in poisha, when this is a partial payment.
     */
    public function partialAmount(): ?int
    {
        return $this->input('payment_status') === PaymentStatus::PartiallyPaid->value
            ? $this->integer('amount')
            : null;
    }
}
