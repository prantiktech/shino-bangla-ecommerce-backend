<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\ReviewSource;
use App\Models\Review;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Editing a review - a customer's, or one staff entered.
 *
 * `comment` is sent in full, empty to clear it. The rating may be corrected
 * too, but rarely should be on a customer's review: the stars are their
 * judgement. `reviewer_name` can be changed on store reviews only.
 */
class UpdateReviewRequest extends FormRequest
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
            'comment' => ['present', 'nullable', 'string', 'max:2000'],
            'rating' => ['sometimes', 'integer', 'min:1', 'max:5'],
            // Only a review staff entered has a name of its own; a customer's
            // is shown under their account name.
            'reviewer_name' => $this->isStoreReview()
                ? ['sometimes', 'string', 'min:2', 'max:100']
                : ['prohibited'],
        ];
    }

    protected function isStoreReview(): bool
    {
        $review = $this->route('review');

        return $review instanceof Review && $review->source === ReviewSource::Store;
    }
}
