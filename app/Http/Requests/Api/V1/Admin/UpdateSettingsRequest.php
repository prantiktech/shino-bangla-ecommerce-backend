<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\SettingKey;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Send only the settings being changed. The rules come from
     * {@see SettingKey::rules()}, so a new setting is validated as soon as it is
     * declared. Uploaded-file settings such as the logo are not accepted here;
     * they have their own upload endpoint.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [];

        foreach (SettingKey::editable() as $key) {
            $rules[$key->value] = ['sometimes', ...$key->rules()];
        }

        return $rules;
    }
}
