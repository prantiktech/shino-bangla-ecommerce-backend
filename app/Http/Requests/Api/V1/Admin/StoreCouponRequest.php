<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\CouponType;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreCouponRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `value` is basis points for a percentage (1000 = 10%) and poisha for a
     * fixed amount. `max_discount` caps what a percentage can take off.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'min:3', 'max:32', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('coupons', 'code')->withoutTrashed()],
            'type' => ['required', Rule::enum(CouponType::class)],
            'value' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'min_purchase' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'max_discount' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'per_user_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Rules that depend on the kind of coupon.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->input('type') === CouponType::Percentage->value && (int) $this->input('value') > 10000) {
                $validator->errors()->add('value', 'A percentage cannot be more than 100% (10000 basis points).');
            }
        }];
    }

    /**
     * Codes are case-insensitive - a shopper typing "welcome" gets the
     * "WELCOME" coupon - so they are stored and compared in one case.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => mb_strtoupper(trim($this->input('code')))]);
        }
    }
}
