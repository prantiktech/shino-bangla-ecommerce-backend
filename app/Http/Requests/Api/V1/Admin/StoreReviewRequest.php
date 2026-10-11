<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Staff entering a review in the back office.
 *
 * `reviewer_name` is the name it is shown under on the product page, shortened
 * like every other ("Rahim Uddin" shows as "Rahim U."). Photos are uploaded to
 * `POST /admin/media` first and attached here by id. The review is published
 * at once, dated today.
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
            'reviewer_name' => ['required', 'string', 'min:2', 'max:100'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'photo_ids' => ['sometimes', 'array', 'max:5'],
            'photo_ids.*' => ['integer', Rule::exists('media', 'id')->whereNull('deleted_at')],
        ];
    }
}
