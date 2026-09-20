<?php

namespace App\Http\Requests\Api\V1\Storefront;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A picture sent with a review.
 *
 * The same kinds of file the back office accepts - no SVG, which can carry
 * script - but a tighter size limit: this endpoint is open to every signed-in
 * customer, and a review photo needs nothing like the resolution a product
 * photograph does.
 */
class StoreReviewPhotoRequest extends FormRequest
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
        $maxKilobytes = min(2048, (int) config('media.max_upload_kb'));
        $maxDimension = (int) config('media.max_dimension');

        return [
            'file' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,webp',
                "max:{$maxKilobytes}",
                "dimensions:max_width={$maxDimension},max_height={$maxDimension}",
            ],
        ];
    }
}
