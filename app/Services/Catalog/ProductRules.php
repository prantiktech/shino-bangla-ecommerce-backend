<?php

namespace App\Services\Catalog;

use App\Enums\ProductStatus;
use App\Models\ProductOptionValue;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The rules a product must satisfy, wherever it comes from: the back office
 * form or a spreadsheet import. Money is in poisha.
 *
 * A product sold in one form sends `option_type_id: null` and a single
 * variant. A product sold in sizes sends the option type and one variant per
 * size, each with its `value` and optional `unit`:
 *
 *     "option_type_id": 2,
 *     "variants": [
 *       { "sku": "FE-CO2-2", "value": "2", "unit": "kg", "price": 350000, "stock": 12 },
 *       { "sku": "FE-CO2-5", "value": "5", "unit": "kg", "price": 720000, "stock": 4 }
 *     ]
 *
 * The first variant is the default.
 */
final class ProductRules
{
    /**
     * How many "Also show in" categories a product may have besides its main one.
     */
    public const int MAX_ADDITIONAL_CATEGORIES = 10;

    /**
     * How many options (Color, Size, Fit...) one product may combine.
     */
    public const int MAX_OPTIONS = 3;

    /**
     * How many values one option may list.
     */
    public const int MAX_OPTION_VALUES = 50;

    /**
     * @param  array<string, mixed>  $input  the payload being validated
     * @param  int|null  $productId  the product being edited, null when creating
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function rules(array $input, ?int $productId, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $hasOption = static fn (): bool => ($input['option_type_id'] ?? null) !== null;
        // The newer form names every option at once; the older one names a
        // single option type and puts each variant's value on the variant.
        $usesOptions = array_key_exists('options', $input);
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
            // "Also show in": more categories to list the product under. The
            // main category is dropped from this list if sent in it too.
            'additional_category_ids' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_ADDITIONAL_CATEGORIES],
            'additional_category_ids.*' => ['integer', 'distinct', Rule::exists('categories', 'id')->whereNull('deleted_at')],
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
            // The product's own delivery charge per zone (heavy items), in
            // poisha. A zone left out uses its normal rate for this product.
            'shipping_charges' => ['sometimes', 'nullable', 'array', 'max:100'],
            'shipping_charges.*.zone_id' => ['required', 'integer', 'distinct', Rule::exists('shipping_zones', 'id')->whereNull('deleted_at')],
            'shipping_charges.*.charge' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'shipping_charge_per_piece' => ['sometimes', 'boolean'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'seo_keywords' => ['sometimes', 'nullable', 'string', 'max:500'],
            'tags' => ['sometimes', 'array', 'max:30'],
            'tags.*' => ['string', 'max:64'],
            'main_image_id' => ['sometimes', 'nullable', 'integer', $media],
            'gallery_image_ids' => ['sometimes', 'array', 'max:50'],
            'gallery_image_ids.*' => ['integer', 'distinct', $media],

            'option_type_id' => [
                ...($usesOptions ? [] : [$creating ? 'present' : 'present_with:variants']),
                'nullable',
                'integer',
                Rule::exists('option_types', 'id')->whereNull('deleted_at'),
            ],
            'options' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_OPTIONS],
            'options.*.option_type_id' => ['required', 'integer', 'distinct', Rule::exists('option_types', 'id')->whereNull('deleted_at')],
            'options.*.values' => ['required', 'array', 'min:1', 'max:'.self::MAX_OPTION_VALUES],
            'options.*.values.*.value' => ['required', 'string', 'max:64'],
            'options.*.values.*.unit' => ['sometimes', 'nullable', 'string', 'max:16'],
            'options.*.values.*.image_id' => ['sometimes', 'nullable', 'integer', $media],
            'variants.*.values' => ['sometimes', 'array', 'max:'.self::MAX_OPTIONS],
            'variants.*.values.*.value' => ['required', 'string', 'max:64'],
            'variants.*.values.*.unit' => ['sometimes', 'nullable', 'string', 'max:16'],
            // Options and variants change together: a new option means new combinations.
            'variants' => [$required, Rule::requiredIf($usesOptions), 'array', 'min:1', 'max:100'],
            'variants.*.id' => $creating ? ['prohibited'] : ['sometimes', 'integer', 'distinct'],
            'variants.*.sku' => [
                'required', 'string', 'max:64', 'distinct:ignore_case', $uniqueSku,
            ],
            'variants.*.value' => [Rule::requiredIf(static fn (): bool => $hasOption() && ! $usesOptions), Rule::prohibitedIf(static fn (): bool => ! $hasOption()), 'nullable', 'string', 'max:64'],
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
     * Rules that span several fields, run after the field rules pass.
     *
     * @param  array<string, mixed>  $input
     */
    public static function check(Validator $validator, array $input): void
    {

        $variants = $input['variants'] ?? null;

        if (! is_array($variants) || $validator->errors()->isNotEmpty()) {
            return;
        }

        $options = array_key_exists('options', $input) ? array_values((array) ($input['options'] ?? [])) : null;

        if ($options !== null && ($input['option_type_id'] ?? null) !== null) {
            $validator->errors()->add('option_type_id', 'Send either options or option_type_id, not both.');

            return;
        }

        if ($options !== null) {
            self::checkOptions($validator, $options, array_values($variants));

            return;
        }

        if (($input['option_type_id'] ?? null) === null && count($variants) !== 1) {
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

    }

    /**
     * The newer form: every variant picks one value of each option, and no
     * two variants pick the same combination.
     *
     * @param  list<mixed>  $options
     * @param  list<mixed>  $variants
     */
    protected static function checkOptions(Validator $validator, array $options, array $variants): void
    {
        $names = [];
        $known = [];

        foreach ($options as $o => $option) {
            $option = (array) $option;
            $names[$o] = 'option '.($o + 1);
            $known[$o] = [];

            foreach (array_values((array) ($option['values'] ?? [])) as $v => $value) {
                $value = (array) $value;
                $key = ProductOptionValue::normalize((string) ($value['value'] ?? ''), isset($value['unit']) ? (string) $value['unit'] : null);

                if (isset($known[$o][$key])) {
                    $validator->errors()->add("options.{$o}.values.{$v}.value", 'This option lists the same value twice.');
                }

                $known[$o][$key] = true;

                // Pictures follow the first option (Color): one per colour.
                if ($o > 0 && ($value['image_id'] ?? null) !== null) {
                    $validator->errors()->add("options.{$o}.values.{$v}.image_id", 'Only the first option\'s values can have a picture.');
                }
            }
        }

        if ($options === []) {
            if (count($variants) !== 1) {
                $validator->errors()->add('variants', 'A product without options has exactly one variant.');
            }

            foreach ($variants as $i => $variant) {
                if ((((array) $variant)['values'] ?? []) !== []) {
                    $validator->errors()->add("variants.{$i}.values", 'This product has no options, so its variant takes no values.');
                }
            }

            return;
        }

        $seen = [];

        foreach ($variants as $i => $variant) {
            $values = array_values((array) (((array) $variant)['values'] ?? []));

            if (count($values) !== count($options)) {
                $validator->errors()->add("variants.{$i}.values", 'Variant '.($i + 1).' needs exactly one value for each of the '.count($options).' options.');

                continue;
            }

            $combination = [];

            foreach ($values as $o => $value) {
                $value = (array) $value;
                $key = ProductOptionValue::normalize((string) ($value['value'] ?? ''), isset($value['unit']) ? (string) $value['unit'] : null);

                if (! isset($known[$o][$key])) {
                    $validator->errors()->add("variants.{$i}.values.{$o}.value", 'Variant '.($i + 1).' uses a value that '.$names[$o].' does not list.');
                }

                $combination[] = $key;
            }

            $id = implode("\u{1F}", $combination);

            if (isset($seen[$id])) {
                $validator->errors()->add("variants.{$i}.values", 'Variant '.($i + 1).' repeats the same combination as variant '.($seen[$id] + 1).'.');
            }

            $seen[$id] ??= $i;
        }
    }
}
