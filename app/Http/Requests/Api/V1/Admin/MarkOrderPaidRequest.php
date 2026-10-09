<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\PaymentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Setting whether an order is paid - recording cash handed over or a bank
 * transfer that has landed, or taking that back when it was recorded by
 * mistake. Leaving `payment_status` out means paid. The note goes in the
 * activity log with the change.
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
        return [
            'payment_status' => ['sometimes', Rule::in([PaymentStatus::Paid->value, PaymentStatus::Unpaid->value])],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
