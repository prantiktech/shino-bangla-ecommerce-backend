<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * JPEG, PNG and WebP only. SVG is refused because it can carry script, and
     * GIF because only the first frame would survive re-encoding. The pixel cap
     * stops a small file that decodes into an enormous bitmap.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $maxKilobytes = (int) config('media.max_upload_kb');
        $maxDimension = (int) config('media.max_dimension');

        return [
            'file' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp',
                "max:{$maxKilobytes}",
                "dimensions:max_width={$maxDimension},max_height={$maxDimension}",
            ],
            'alt' => ['nullable', 'string', 'max:255'],
        ];
    }
}
