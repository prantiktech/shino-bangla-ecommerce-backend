<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\FraudProviderName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Setting up one fraud-check service: switching it on or off, its address
 * and its key.
 *
 * Keys are write-only. A key left out, or sent empty, keeps the one already
 * saved, so the settings form can show the masked value and send a key only
 * when the owner types a new one.
 */
class UpdateFraudProviderRequest extends FormRequest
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
        $provider = FraudProviderName::from((string) $this->route('provider'));
        $credentials = array_keys($provider->credentialFields());

        $rules = [
            'is_enabled' => ['sometimes', 'boolean'],
            'credentials' => ['sometimes', 'array:'.implode(',', $credentials)],
        ];

        foreach ($credentials as $key) {
            $rules["credentials.{$key}"] = ['sometimes', 'nullable', 'string', 'max:500', ...$provider->credentialRules($key)];
        }

        return $rules;
    }
}
