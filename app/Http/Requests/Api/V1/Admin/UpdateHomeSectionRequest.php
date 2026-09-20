<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Changing a section. The type is fixed once it exists - a section that
 * changed kind would keep items that no longer mean anything; delete it and
 * add the one you want instead.
 */
class UpdateHomeSectionRequest extends FormRequest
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
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],

            'settings' => ['sometimes', 'nullable', 'array'],
            'settings.limit' => ['sometimes', 'integer', 'min:1', 'max:48'],
            'settings.category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'settings.mode' => ['sometimes', 'string', 'in:latest,best_selling,popular,rating,discounted'],

            'item_ids' => ['sometimes', 'array', 'max:48'],
            'item_ids.*' => ['integer', 'min:1'],
        ];
    }
}
