<?php

namespace App\Services\Catalog\Spreadsheet;

use App\Services\Money\Money;

/**
 * The columns of a product spreadsheet, shared by import, export and the
 * blank template - so an exported file can be edited and imported straight
 * back.
 *
 * One row per variant. Rows with the same `slug` (or, without a slug, the
 * same `name`) are one product; a product sold in one form is a single row
 * with `option` blank. Product-level columns are read from a product's first
 * row.
 *
 * A product with several options (Color and Size) names them in `option`,
 * `option_2` and `option_3`, and each row gives that variant's `value`,
 * `value_2`... - one row per combination.
 *
 * `category` is the main category (VAT, breadcrumb, reports). `also_in` lists
 * more categories to show the product under, as slugs or names separated by
 * commas; left blank on an update, the product keeps the ones it has.
 *
 * Money columns hold taka, the way people type prices (`3500` or `3500.50`),
 * not the poisha the API uses: a spreadsheet is edited by hand.
 */
final class ProductColumns
{
    /**
     * @var list<string>
     */
    public const array HEADERS = [
        'name', 'slug', 'category', 'brand', 'status',
        'option', 'value', 'unit', 'sku',
        'price', 'discount_price', 'cost_price', 'stock', 'low_stock_threshold',
        'min_order_qty', 'max_order_qty', 'weight_grams',
        'short_description', 'description', 'tags', 'video_url',
        'featured', 'trending', 'new_arrival', 'best_seller',
        'seo_title', 'seo_description', 'seo_keywords',
        // Last, so files made before they existed keep their column order.
        'also_in',
        'option_2', 'value_2', 'unit_2',
        'option_3', 'value_3', 'unit_3',
    ];

    /**
     * The option columns: the first option, then the second and third.
     *
     * @var list<array{0: string, 1: string, 2: string}>
     */
    public const array OPTION_COLUMNS = [
        ['option', 'value', 'unit'],
        ['option_2', 'value_2', 'unit_2'],
        ['option_3', 'value_3', 'unit_3'],
    ];

    /**
     * @var list<string>
     */
    public const array MONEY = ['price', 'discount_price', 'cost_price'];

    /**
     * @var list<string>
     */
    public const array FLAGS = ['featured', 'trending', 'new_arrival', 'best_seller'];

    /**
     * Taka as typed in a cell ("3,500.50", "৩৫০০") to poisha, or null when
     * the cell is not a number.
     */
    public static function toPoisha(string $taka): ?int
    {
        $normalised = str_replace([',', ' ', '৳'], '', strtr($taka, [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
        ]));

        if (! is_numeric($normalised)) {
            return null;
        }

        return (int) round((float) $normalised * 100);
    }

    /**
     * Poisha to taka for a cell, without trailing zeros: 350000 is "3500",
     * 350050 is "3500.5".
     */
    public static function toTaka(?int $poisha): string
    {
        return Money::toTaka($poisha);
    }

    /**
     * "yes", "1", "true", "y" as true; anything else false.
     */
    public static function toBool(string $cell): bool
    {
        return in_array(mb_strtolower(trim($cell)), ['1', 'yes', 'y', 'true', 'হ্যাঁ'], true);
    }
}
