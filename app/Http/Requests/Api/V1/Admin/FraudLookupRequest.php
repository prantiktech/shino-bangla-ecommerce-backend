<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Checking any mobile number by hand, without an order.
 */
class FraudLookupRequest extends FormRequest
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
            'phone' => ['required', 'string', new ContactIdentifier(phoneOnly: true)],
            'provider' => ['sometimes', 'boolean'],
        ];
    }
}
