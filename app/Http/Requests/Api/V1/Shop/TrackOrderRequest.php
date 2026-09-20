<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Looking up an order without signing in.
 */
class TrackOrderRequest extends FormRequest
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
            'number' => ['required', 'string', 'max:24'],
            'phone' => ['required', 'string', new ContactIdentifier(phoneOnly: true)],
        ];
    }
}
