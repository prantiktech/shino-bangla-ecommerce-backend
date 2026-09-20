<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\HomeSectionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

/**
 * A new row on the home page.
 *
 * `item_ids` is for the sections that are picked by hand - a custom row of
 * products, a chosen set of categories or brands - and is ignored by the rest.
 * `settings` carries what differs by type: `limit`, `category_id`, `mode`.
 */
class StoreHomeSectionRequest extends FormRequest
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
            'type' => ['required', new Enum(HomeSectionType::class)],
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

    /**
     * A section built from one category is useless without the category, and
     * saying so here beats an empty row appearing on the shop.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $type = HomeSectionType::tryFrom((string) $this->input('type'));

                if ($type?->needsCategory() === true && ! is_numeric($this->input('settings.category_id'))) {
                    $validator->errors()->add('settings.category_id', 'Choose the category this section shows.');
                }
            },
        ];
    }
}
