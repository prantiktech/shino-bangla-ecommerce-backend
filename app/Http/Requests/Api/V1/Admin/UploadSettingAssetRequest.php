<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UploadSettingAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * SVG is refused even though logos are often drawn in it: an SVG is a
     * document that can carry script, and it would be served from the API's
     * own domain.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:png,jpg,jpeg,webp,ico', 'max:2048'],
        ];
    }
}
