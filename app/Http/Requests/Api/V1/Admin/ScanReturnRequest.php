<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A scan on the returns tab: the order number from the invoice barcode, and
 * an optional note on why it came back.
 */
class ScanReturnRequest extends FormRequest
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
            'number' => ['required', 'string', 'max:32'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
