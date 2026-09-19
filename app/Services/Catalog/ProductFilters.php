<?php

namespace App\Services\Catalog;

use Illuminate\Http\Request;

/**
 * What a shopper asked the product list for, read once from the query string
 * and normalised, so the list, the facets and the cache key all agree on it.
 *
 * Money is in poisha.
 */
final readonly class ProductFilters
{
    public const array SORTS = ['relevance', 'newest', 'price_asc', 'price_desc', 'popular', 'best_selling', 'rating', 'name'];

    public const array FLAGS = ['featured', 'trending', 'new_arrival', 'best_seller', 'on_sale'];

    /**
     * @param  list<string>  $brands  brand slugs
     * @param  array<int, list<string>>  $options  option type id => normalised values ("5kg")
     */
    public function __construct(
        public ?string $category = null,
        public array $brands = [],
        public ?int $priceMin = null,
        public ?int $priceMax = null,
        public array $options = [],
        public ?float $ratingMin = null,
        public bool $inStockOnly = false,
        public ?string $flag = null,
        public ?string $query = null,
        public string $sort = 'newest',
    ) {}

    public static function fromRequest(Request $request): self
    {
        $options = [];

        foreach ((array) $request->query('option', []) as $typeId => $values) {
            $values = array_values(array_filter(array_map(
                static fn (mixed $value): string => is_scalar($value) ? ProductNormalizer::optionValue((string) $value) : '',
                is_array($values) ? $values : explode(',', (string) $values),
            )));

            if (is_numeric($typeId) && $values !== []) {
                sort($values);
                $options[(int) $typeId] = $values;
            }
        }

        ksort($options);

        $brands = $request->query('brand', []);
        $brands = array_values(array_filter(array_map('strval', is_array($brands) ? $brands : explode(',', (string) $brands))));
        sort($brands);

        $query = trim($request->string('q')->toString());
        $sort = $request->string('sort')->toString();
        $flag = $request->string('flag')->toString();

        return new self(
            category: $request->filled('category') ? $request->string('category')->toString() : null,
            brands: $brands,
            priceMin: $request->filled('price_min') ? max(0, $request->integer('price_min')) : null,
            priceMax: $request->filled('price_max') ? max(0, $request->integer('price_max')) : null,
            options: $options,
            ratingMin: $request->filled('rating_min') ? min(5.0, max(0.0, $request->float('rating_min'))) : null,
            inStockOnly: $request->boolean('in_stock'),
            flag: in_array($flag, self::FLAGS, true) ? $flag : null,
            query: $query !== '' ? $query : null,
            sort: in_array($sort, self::SORTS, true) ? $sort : ($query !== '' ? 'relevance' : 'newest'),
        );
    }

    /**
     * A copy without one dimension, for facets: the brand counts should show
     * how many products each brand would have with the other filters applied,
     * not only the brands already picked.
     */
    public function without(string $dimension): self
    {
        return new self(
            category: $this->category,
            brands: $dimension === 'brand' ? [] : $this->brands,
            priceMin: $dimension === 'price' ? null : $this->priceMin,
            priceMax: $dimension === 'price' ? null : $this->priceMax,
            options: $dimension === 'option' ? [] : $this->options,
            ratingMin: $dimension === 'rating' ? null : $this->ratingMin,
            inStockOnly: $this->inStockOnly,
            flag: $this->flag,
            query: $this->query,
            sort: $this->sort,
        );
    }

    /**
     * A stable key for caching results for exactly these filters.
     */
    public function cacheKey(): string
    {
        return md5((string) json_encode(get_object_vars($this)));
    }
}
