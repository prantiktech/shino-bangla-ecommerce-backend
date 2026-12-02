<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Requests\Api\V1\Shop\Concerns\ChecksOutAnOrder;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * An order staff took by phone, Facebook or WhatsApp, placed for the customer.
 *
 * The customer's mobile number is required - it is how the shop and the
 * courier reach them, and how the order finds their account if they have one.
 * Payment is cash on delivery or bank transfer; when the customer has already
 * paid, `payment_status` says so (`paid`, or `partially_paid` with the
 * `amount` received so far, in poisha).
 */
class StoreStaffOrderRequest extends FormRequest
{
    use ChecksOutAnOrder;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $partial = $this->input('payment_status') === PaymentStatus::PartiallyPaid->value;

        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['array:variant_id,quantity'],
            'items.*.variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:10000'],

            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', new ContactIdentifier(phoneOnly: true)],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:255'],

            'address' => ['required', 'array'],
            'address.line1' => ['required', 'string', 'max:255'],
            'address.line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.area' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.district_id' => ['required', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'address.postcode' => ['sometimes', 'nullable', 'string', 'max:16'],

            'coupon_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'shipping_charge' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],

            'payment_method' => ['required', Rule::in([PaymentMethod::CashOnDelivery->value, PaymentMethod::BankTransfer->value])],
            'payment_status' => ['sometimes', Rule::in([
                PaymentStatus::Unpaid->value,
                PaymentStatus::Paid->value,
                PaymentStatus::PartiallyPaid->value,
            ])],
            'amount' => [
                Rule::requiredIf($partial),
                Rule::prohibitedIf(! $partial),
                'integer',
                'min:1',
            ],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one product.',
            'items.min' => 'Add at least one product.',
            'address.line1.required' => 'Enter the delivery address.',
            'address.district_id.required' => 'Choose the district, which sets the delivery charge.',
            'amount.required' => 'Enter how much has been paid so far.',
            'amount.prohibited' => 'An amount is only sent with a partial payment.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePhones(['phone']);

        if (is_string($this->input('coupon_code'))) {
            $this->merge(['coupon_code' => mb_strtoupper(trim($this->string('coupon_code')->toString()))]);
        }
    }

    /**
     * The client's own key for this order, so a retried request cannot place
     * it twice.
     */
    public function idempotencyKey(): ?string
    {
        $key = trim((string) $this->header('Idempotency-Key', ''));

        return $key === '' ? null : mb_substr($key, 0, 64);
    }
}
