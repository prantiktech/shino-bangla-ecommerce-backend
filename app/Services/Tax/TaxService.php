<?php

namespace App\Services\Tax;

use App\Enums\CacheNamespace;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Services\Cache\CacheVersion;
use App\Services\Money\Money;
use App\Services\Settings\SettingsRepository;
use Illuminate\Support\Facades\Cache;

/**
 * VAT rates and amounts.
 *
 * A product's rate is its category's, or failing that the nearest ancestor
 * category's that sets one, or failing that the store default. Prices are
 * entered without VAT; VAT is added on top at checkout.
 *
 * Every category's effective rate is worked out in one pass over the tree and
 * cached, so looking one up costs nothing on a request.
 */
class TaxService
{
    public function __construct(
        protected SettingsRepository $settings,
        protected CacheVersion $versions,
    ) {}

    /**
     * The VAT rate in basis points (1500 = 15%) for products in a category.
     */
    public function rateForCategory(?int $categoryId): int
    {
        $rates = $this->rates();

        return $categoryId !== null && isset($rates[$categoryId])
            ? $rates[$categoryId]
            : $this->settings->integer(SettingKey::DefaultVatRate);
    }

    /**
     * VAT on an amount at a rate, rounded half up to the poisha.
     */
    public function vatOn(int $amount, int $rateBasisPoints): int
    {
        return Money::percentOf($amount, $rateBasisPoints);
    }

    /**
     * Effective rate for every category, keyed by id.
     *
     * @return array<int, int>
     */
    public function rates(): array
    {
        /** @var array<int, int> */
        return Cache::remember(
            $this->versions->key('vat-rates', CacheNamespace::Catalog, CacheNamespace::Settings),
            now()->addDay(),
            fn (): array => $this->compute(),
        );
    }

    /**
     * Walk the tree in nested-set order, so every parent is resolved before
     * its children, and let each category inherit its parent's rate unless it
     * sets its own.
     *
     * @return array<int, int>
     */
    protected function compute(): array
    {
        $default = $this->settings->integer(SettingKey::DefaultVatRate);
        $rates = [];

        $categories = Category::query()->orderBy('_lft')->get(['id', 'parent_id', 'vat_rate_bp']);

        foreach ($categories as $category) {
            $inherited = $category->parent_id !== null ? ($rates[$category->parent_id] ?? $default) : $default;
            $rates[$category->id] = $category->vat_rate_bp ?? $inherited;
        }

        return $rates;
    }
}
