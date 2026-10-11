<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\CourierName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Setting up one courier: switching it on or off, test or live, its keys and
 * its pickup store.
 *
 * Keys are write-only. A key left out, or sent empty, keeps the one already
 * saved, so the settings form can show masked values and only send the ones
 * the owner typed over.
 */
class UpdateCourierRequest extends FormRequest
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
        $courier = CourierName::from((string) $this->route('courier'));
        $credentials = array_keys($courier->credentialFields());
        $options = array_keys($courier->optionFields());

        $rules = [
            'is_enabled' => ['sometimes', 'boolean'],
            'is_sandbox' => ['sometimes', 'boolean'],
            'credentials' => ['sometimes', 'array:'.implode(',', $credentials)],
            'options' => $options === [] ? ['prohibited'] : ['sometimes', 'array:'.implode(',', $options)],
        ];

        foreach ($credentials as $key) {
            $rules["credentials.{$key}"] = ['sometimes', 'nullable', 'string', 'max:500'];
        }

        foreach ($options as $key) {
            $rules["options.{$key}"] = ['sometimes', 'nullable', 'integer', 'min:1'];
        }

        return $rules;
    }
}
