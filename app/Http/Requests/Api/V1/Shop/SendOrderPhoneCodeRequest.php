<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Asking for the code that proves an order's mobile number.
 */
class SendOrderPhoneCodeRequest extends FormRequest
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
        ];
    }
}
