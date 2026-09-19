<?php

namespace App\Services\Catalog;

use App\Enums\CacheNamespace;
use App\Models\OptionType;
use App\Services\Cache\CacheVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The counts beside each filter in the shop sidebar: how many products each
 * brand, size and rating would leave, and the price range available.
 *
 * Each group is counted with every other filter applied but its own, so
 * ticking one brand still shows the others as options to add. Cached for a
 * few minutes per set of filters.
 */
class ProductFacets
{
    protected const int TTL = 300;

    public function __construct(
        protected ProductCatalog $catalog,
        protected CatalogIndex $index,
        protected CacheVersion $versions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(ProductFilters $filters): array
    {
        /** @var array<string, mixed> */
        return Cache::remember(
            $this->versions->key("catalog-facets:{$filters->cacheKey()}", CacheNamespace::Catalog),
            self::TTL,
            fn (): array => [
                'brands' => $this->brands($filters->without('brand')),
                'price' => $this->price($filters->without('price')),
                'options' => $this->options($filters->without('option')),
                'ratings' => $this->ratings($filters->without('rating')),
                'in_stock' => $this->catalog->filtered($filters)[0]->where('in_stock', true)->count(),
            ],
        );
    }

    /**
     * @return list<array{id: int, name: string, slug: string, count: int}>
     */
    protected function brands(ProductFilters $filters): array
    {
        $counts = $this->catalog->filtered($filters)[0]
            ->whereNotNull('brand_id')
            ->toBase()
            ->selectRaw('brand_id, count(*) as aggregate')
            ->groupBy('brand_id')
            ->pluck('aggregate', 'brand_id');

        $brands = [];

        foreach ($this->index->brands() as $id => $brand) {
            if (isset($counts[$id])) {
                $brands[] = ['id' => $id, 'name' => $brand['name'], 'slug' => $brand['slug'], 'count' => (int) $counts[$id]];
            }
        }

        return $brands;
    }

    /**
     * @return array{min: int, max: int}
     */
    protected function price(ProductFilters $filters): array
    {
        $row = $this->catalog->filtered($filters)[0]
            ->toBase()
            ->selectRaw('min(min_price) as low, max(min_price) as high')
            ->first();

        return [
            'min' => (int) ($row->low ?? 0),
            'max' => (int) ($row->high ?? 0),
        ];
    }

    /**
     * Per option type (Weight, Size...), each value with how many products
     * offer it.
     *
     * @return list<array{id: int, name: string, values: list<array{value: string, label: string, count: int}>}>
     */
    protected function options(ProductFilters $filters): array
    {
        $productIds = $this->catalog->filtered($filters)[0]->select('products.id');

        $rows = DB::table('product_option_values as pov')
            ->join('variant_option_values as vov', 'vov.product_option_value_id', '=', 'pov.id')
            ->join('product_variants as pv', 'pv.id', '=', 'vov.product_variant_id')
            ->where('pv.is_active', true)
            ->whereNull('pv.deleted_at')
            ->whereIn('pv.product_id', $productIds)
            ->groupBy('pov.option_type_id', 'pov.normalized')
            ->selectRaw('pov.option_type_id, pov.normalized, min(pov.value) as value, min(pov.unit) as unit, count(distinct pv.product_id) as aggregate')
            ->orderBy('pov.option_type_id')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $names = OptionType::query()->whereKey($rows->pluck('option_type_id')->unique()->all())->pluck('name', 'id');
        $groups = [];

        foreach ($rows as $row) {
            $typeId = (int) $row->option_type_id;
            $groups[$typeId] ??= ['id' => $typeId, 'name' => (string) ($names[$typeId] ?? ''), 'values' => []];
            $groups[$typeId]['values'][] = [
                'value' => (string) $row->normalized,
                'label' => trim($row->value.' '.($row->unit ?? '')),
                'count' => (int) $row->aggregate,
            ];
        }

        foreach ($groups as &$group) {
            // Numbers in numeric order ("2 kg" before "10 kg"), then the rest.
            usort($group['values'], static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        }

        return array_values($groups);
    }

    /**
     * How many products are rated at least 4, 3, 2 and 1 stars.
     *
     * @return list<array{min: int, count: int}>
     */
    protected function ratings(ProductFilters $filters): array
    {
        $row = $this->catalog->filtered($filters)[0]
            ->toBase()
            ->selectRaw('sum(case when rating_avg >= 4 then 1 else 0 end) as r4')
            ->selectRaw('sum(case when rating_avg >= 3 then 1 else 0 end) as r3')
            ->selectRaw('sum(case when rating_avg >= 2 then 1 else 0 end) as r2')
            ->selectRaw('sum(case when rating_avg >= 1 then 1 else 0 end) as r1')
            ->first();

        return array_map(
            static fn (int $stars): array => ['min' => $stars, 'count' => (int) ($row->{"r{$stars}"} ?? 0)],
            [4, 3, 2, 1],
        );
    }
}
