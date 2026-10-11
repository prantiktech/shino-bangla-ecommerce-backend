<?php

namespace App\Http\Requests\Api\V1\Storefront;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Writing a review of a product. Any registered customer may review any
 * product on sale, once; buying it first is not required.
 *
 * `rating` is the only thing required: stars alone are a perfectly good
 * review, and insisting on words puts people off leaving one at all. Photos
 * are uploaded first to `POST /me/reviews/photos` and attached here by id.
 */
class StoreReviewRequest extends FormRequest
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
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'photo_ids' => ['sometimes', 'array', 'max:5'],
            'photo_ids.*' => ['integer', Rule::exists('media', 'id')],
        ];
    }
}
