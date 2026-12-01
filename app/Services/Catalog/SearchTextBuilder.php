<?php

namespace App\Services\Catalog;

use App\Models\Category;
use App\Models\Product;
use Normalizer;

/**
 * Builds the text a product is found by: its name, brand, category path,
 * the categories it is also shown in, tags, SKUs and option values, in one
 * normalised string.
 *
 * Normalising here, once, is what lets search match however the shopper
 * typed: Bangla is brought to one Unicode form (the same word can be encoded
 * two ways), Bangla digits become ASCII ones so "৫ কেজি" finds "5 kg", and
 * case is folded.
 */
class SearchTextBuilder
{
    public function build(Product $product): string
    {
        // Fresh each time: the "Also show in" list may have just been changed.
        $product->load('additionalCategories');
        $product->loadMissing(['brand', 'tags', 'variants.optionValues']);

        $parts = [$product->name, $product->brand?->name];

        foreach (Category::tree()->ancestorsAndSelf($product->category_id, ['name'])->pluck('name') as $name) {
            $parts[] = (string) $name;
        }

        // Also found under the categories it is "also shown in".
        foreach ($product->additionalCategories as $category) {
            $parts[] = (string) $category->name;
        }

        foreach ($product->tags as $tag) {
            $parts[] = $tag->name;
        }

        foreach ($product->variants as $variant) {
            $parts[] = $variant->sku;

            foreach ($variant->optionValues as $value) {
                $parts[] = $value->label();
            }
        }

        return self::normalize(implode(' ', array_unique(array_filter($parts))));
    }

    /**
     * The same normalisation applied to what a shopper searches for.
     */
    public static function normalize(string $text): string
    {
        $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
        $text = strtr($text, [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
        ]);

        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($text)));
    }
}
