<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MoveCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * `parent_id` null moves it to the top level. `position` is its place among
     * the new siblings, 0 being first; leave it out to put it last.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'parent_id' => ['present', 'nullable', 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'position' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }
}
