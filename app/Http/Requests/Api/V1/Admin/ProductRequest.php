<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\ProductStatus;
use App\Models\Product;
use App\Models\ProductOptionValue;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The shape of a product as the back office sends it, shared by create and
 * edit.
 *
 * Money is in poisha. A product sold in one form sends `option_type_id: null`
 * and a single variant. A product sold in sizes sends the option type and one
 * variant per size, each with its `value` and optional `unit`:
 *
 *     "option_type_id": 2,
 *     "variants": [
 *       { "sku": "FE-CO2-2", "value": "2", "unit": "kg", "price": 350000, "stock": 12 },
 *       { "sku": "FE-CO2-5", "value": "5", "unit": "kg", "price": 720000, "stock": 4 }
 *     ]
 *
 * The first variant is the default.
 */
abstract class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Whether this is a new product, where name, category and variants are
     * required rather than optional.
     */
    abstract protected function creating(): bool;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $required = $this->creating() ? 'required' : 'sometimes';
        $product = $this->route('product');
        $productId = $product instanceof Product ? $product->id : null;
        $hasOption = fn (): bool => $this->input('option_type_id') !== null;
        $media = Rule::exists('media', 'id')->whereNull('deleted_at');

        // A SKU may repeat within this product's own variants being edited,
        // but not clash with any other product's.
        $uniqueSku = Rule::unique('product_variants', 'sku')->withoutTrashed();

        if ($productId !== null) {
            $uniqueSku->whereNot('product_id', $productId);
        }

        return [
            'name' => [$required, 'string', 'min:1', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:180'],
            'brand_id' => ['sometimes', 'nullable', 'integer', Rule::exists('brands', 'id')->whereNull('deleted_at')],
            'category_id' => [$required, 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'specifications' => ['sometimes', 'nullable', 'array', 'max:100'],
            'specifications.*.key' => ['required', 'string', 'max:100'],
            'specifications.*.value' => ['required', 'string', 'max:1000'],
            'video_url' => ['sometimes', 'nullable', 'url:https', 'max:2048'],
            'status' => ['sometimes', Rule::enum(ProductStatus::class)],
            'is_featured' => ['sometimes', 'boolean'],
            'is_trending' => ['sometimes', 'boolean'],
            'is_new_arrival' => ['sometimes', 'boolean'],
            'is_best_seller' => ['sometimes', 'boolean'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_keywords' => ['sometimes', 'nullable', 'string', 'max:500'],
            'tags' => ['sometimes', 'array', 'max:30'],
            'tags.*' => ['string', 'max:64'],
            'main_image_id' => ['sometimes', 'nullable', 'integer', $media],
            'gallery_image_ids' => ['sometimes', 'array', 'max:50'],
            'gallery_image_ids.*' => ['integer', 'distinct', $media],

            'option_type_id' => [
                $this->creating() ? 'present' : 'present_with:variants',
                'nullable',
                'integer',
                Rule::exists('option_types', 'id')->whereNull('deleted_at'),
            ],
            'variants' => [$required, 'array', 'min:1', 'max:100'],
            'variants.*.id' => $this->creating() ? ['prohibited'] : ['sometimes', 'integer', 'distinct'],
            'variants.*.sku' => [
                'required', 'string', 'max:64', 'distinct:ignore_case', $uniqueSku,
            ],
            'variants.*.value' => [Rule::requiredIf($hasOption), Rule::prohibitedIf(fn (): bool => ! $hasOption()), 'nullable', 'string', 'max:64'],
            'variants.*.unit' => ['sometimes', 'nullable', 'string', 'max:16'],
            'variants.*.price' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'variants.*.discount_price' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'variants.*.cost_price' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'variants.*.stock' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'variants.*.low_stock_threshold' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'variants.*.min_order_qty' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'variants.*.max_order_qty' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'variants.*.weight_grams' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'variants.*.image_id' => ['sometimes', 'nullable', 'integer', $media],
            'variants.*.is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Rules that span several fields.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $variants = $this->input('variants');

            if (! is_array($variants) || $validator->errors()->isNotEmpty()) {
                return;
            }

            if ($this->input('option_type_id') === null && count($variants) !== 1) {
                $validator->errors()->add('variants', 'A product without options has exactly one variant.');
            }

            $seen = [];

            foreach (array_values($variants) as $index => $variant) {
                if (! is_array($variant)) {
                    continue;
                }

                if (isset($variant['discount_price']) && $variant['discount_price'] >= $variant['price']) {
                    $validator->errors()->add("variants.{$index}.discount_price", 'The discount price must be lower than the price.');
                }

                if (isset($variant['max_order_qty']) && $variant['max_order_qty'] < ($variant['min_order_qty'] ?? 1)) {
                    $validator->errors()->add("variants.{$index}.max_order_qty", 'The maximum order must not be below the minimum.');
                }

                if (isset($variant['value'])) {
                    $key = ProductOptionValue::normalize((string) $variant['value'], isset($variant['unit']) ? (string) $variant['unit'] : null);

                    if (isset($seen[$key])) {
                        $validator->errors()->add("variants.{$index}.value", 'Two variants cannot have the same value.');
                    }

                    $seen[$key] = true;
                }
            }
        }];
    }
}
