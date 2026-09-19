<?php

namespace App\Services\Catalog;

use App\Models\ProductOptionValue;

/**
 * Normalises values shoppers send, the same way stored values were
 * normalised, so they compare equal.
 */
final class ProductNormalizer
{
    /**
     * "5 kg", "5KG", "৫ কেজি" as sent in a filter, in the form option values
     * are stored and matched on.
     */
    public static function optionValue(string $value): string
    {
        return ProductOptionValue::normalize($value, null);
    }
}
