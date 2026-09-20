<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class BulkProductImagesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Up to 20 images per request, each named after a SKU (see
     * `BulkImageUploader`). Send larger batches in several requests.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => [
                'file',
                'mimes:jpg,jpeg,png,webp',
                'max:'.(int) config('media.max_upload_kb'),
                'dimensions:max_width='.(int) config('media.max_dimension').',max_height='.(int) config('media.max_dimension'),
            ],
        ];
    }
}
