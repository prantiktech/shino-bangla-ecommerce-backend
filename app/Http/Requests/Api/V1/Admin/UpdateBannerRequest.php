<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\BannerType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * Changing a banner. Everything is optional; only what is sent changes.
 */
class UpdateBannerRequest extends FormRequest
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
            'type' => ['sometimes', new Enum(BannerType::class)],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:500'],
            'button_label' => ['sometimes', 'nullable', 'string', 'max:64'],
            'link_url' => ['sometimes', 'nullable', 'string', 'max:2048', 'url'],
            'is_active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
            'image_id' => ['sometimes', 'integer', Rule::exists('media', 'id')],
            'mobile_image_id' => ['sometimes', 'nullable', 'integer', Rule::exists('media', 'id')],
        ];
    }
}
