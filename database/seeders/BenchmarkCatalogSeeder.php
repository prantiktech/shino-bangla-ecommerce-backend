<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\OptionType;
use App\Services\Catalog\SearchTextBuilder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A catalogue the size the store expects - 10,000 products, around 25,000
 * variants, 300 nested categories, 150 brands, a third of the names in
 * Bangla - for measuring storefront speed with `php artisan catalog:benchmark`.
 *
 * Never run against real data: point DB_DATABASE at a scratch database.
 *
 *     DB_DATABASE=ecommerce_api_benchmark php artisan migrate --seed --seeder=BenchmarkCatalogSeeder
 *
 * Rows are bulk inserted rather than created through the models, so it takes
 * seconds rather than minutes; summary columns are computed the same way the
 * application computes them.
 */
class BenchmarkCatalogSeeder extends Seeder
{
    protected const int PRODUCTS = 10_000;

    protected const int CHUNK = 500;

    /** @var list<string> */
    protected const array BANGLA = [
        'অগ্নি নির্বাপক', 'হেক্স বোল্ট', 'নাট', 'ওয়াশার', 'স্ক্রু', 'ফায়ার হোস', 'ধোঁয়া সনাক্তকারী',
        'অ্যালার্ম', 'হেলমেট', 'গ্লাভস', 'নিরাপত্তা জুতা', 'তার', 'পাইপ', 'ভালভ', 'ক্ল্যাম্প',
    ];

    /** @var list<string> */
    protected const array ENGLISH = [
        'Fire Extinguisher', 'Hex Bolt', 'Lock Nut', 'Flat Washer', 'Wood Screw', 'Fire Hose', 'Smoke Detector',
        'Fire Alarm', 'Safety Helmet', 'Work Gloves', 'Safety Shoes', 'Steel Wire', 'GI Pipe', 'Ball Valve', 'Hose Clamp',
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('The benchmark catalogue must never be seeded in production.');
        }

        mt_srand(20260920);

        $categories = $this->categories();
        $brands = $this->brands();
        $options = [
            OptionType::query()->firstOrCreate(['name' => 'Weight'])->id => ['kg', ['1', '2', '5', '6', '9', '12']],
            OptionType::query()->firstOrCreate(['name' => 'Size'])->id => [null, ['M6', 'M8', 'M10', 'M12', 'M16']],
            OptionType::query()->firstOrCreate(['name' => 'Volume'])->id => ['L', ['1', '5', '10', '20']],
        ];

        $leafCategories = array_keys(array_filter($categories, static fn (array $category): bool => $category['leaf']));
        $now = now();
        $sku = 0;

        for ($offset = 0; $offset < self::PRODUCTS; $offset += self::CHUNK) {
            DB::transaction(function () use ($offset, $categories, $brands, $options, $leafCategories, $now, &$sku): void {
                $products = [];
                $plans = [];

                for ($i = $offset; $i < min($offset + self::CHUNK, self::PRODUCTS); $i++) {
                    $bangla = $i % 3 === 0;
                    $pool = $bangla ? self::BANGLA : self::ENGLISH;
                    $name = $pool[mt_rand(0, count($pool) - 1)].' '.($bangla ? 'মডেল' : 'Model').' '.($i + 1);
                    $categoryId = $leafCategories[mt_rand(0, count($leafCategories) - 1)];
                    $brandId = mt_rand(0, 9) === 0 ? null : array_rand($brands);
                    $typeId = mt_rand(0, 9) < 4 ? null : array_rand($options);
                    $values = $typeId === null ? [null] : array_slice($options[$typeId][1], 0, mt_rand(2, 4));

                    $variants = [];
                    foreach ($values as $position => $value) {
                        $price = mt_rand(50, 50_000) * 100;
                        $variants[] = [
                            'sku' => 'BM-'.str_pad((string) ++$sku, 6, '0', STR_PAD_LEFT),
                            'value' => $value,
                            'unit' => $typeId === null ? null : $options[$typeId][0],
                            'price' => $price,
                            'discount_price' => mt_rand(0, 4) === 0 ? intdiv($price * 9, 10) : null,
                            'stock' => mt_rand(0, 5) === 0 ? 0 : mt_rand(1, 300),
                            'position' => $position,
                        ];
                    }

                    $effective = array_map(static fn (array $v): int => $v['discount_price'] ?? $v['price'], $variants);
                    $searchParts = [$name, $brandId === null ? null : $brands[$brandId], ...$categories[$categoryId]['path']];
                    foreach ($variants as $variant) {
                        $searchParts[] = $variant['sku'];
                        $searchParts[] = trim(($variant['value'] ?? '').' '.($variant['unit'] ?? ''));
                    }

                    $products[] = [
                        'name' => $name,
                        'slug' => Str::slug($name).'-'.($i + 1),
                        'brand_id' => $brandId,
                        'category_id' => $categoryId,
                        'short_description' => 'Benchmark product '.($i + 1),
                        'status' => mt_rand(0, 19) === 0 ? 'draft' : 'active',
                        'is_featured' => mt_rand(0, 19) === 0,
                        'is_trending' => mt_rand(0, 19) === 0,
                        'is_new_arrival' => mt_rand(0, 9) === 0,
                        'is_best_seller' => mt_rand(0, 19) === 0,
                        'min_price' => min($effective),
                        'max_price' => max($effective),
                        'in_stock' => max(array_column($variants, 'stock')) > 0,
                        'rating_avg' => mt_rand(0, 50) / 10,
                        'rating_count' => mt_rand(0, 200),
                        'sold_count' => mt_rand(0, 5_000),
                        'view_count' => mt_rand(0, 50_000),
                        'search_text' => SearchTextBuilder::normalize(implode(' ', array_filter($searchParts))),
                        'published_at' => $now->copy()->subMinutes($i),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $plans[] = ['type' => $typeId, 'variants' => $variants];
                }

                DB::table('products')->insert($products);

                $ids = DB::table('products')->whereIn('slug', array_column($products, 'slug'))->pluck('id', 'slug');
                $this->insertVariants($products, $plans, $ids->all(), $now);
            });
        }

        $this->command->info('Seeded '.self::PRODUCTS.' products.');
    }

    /**
     * @param  list<array<string, mixed>>  $products
     * @param  list<array{type: int|null, variants: list<array<string, mixed>>}>  $plans
     * @param  array<string, int>  $ids
     */
    protected function insertVariants(array $products, array $plans, array $ids, mixed $now): void
    {
        foreach ($products as $index => $product) {
            $productId = (int) $ids[$product['slug']];
            $plan = $plans[$index];
            $valueIds = [];

            if ($plan['type'] !== null) {
                $optionId = DB::table('product_options')->insertGetId([
                    'product_id' => $productId, 'option_type_id' => $plan['type'], 'position' => 0,
                    'created_at' => $now, 'updated_at' => $now,
                ]);

                foreach ($plan['variants'] as $position => $variant) {
                    $valueIds[$position] = DB::table('product_option_values')->insertGetId([
                        'product_option_id' => $optionId,
                        'option_type_id' => $plan['type'],
                        'value' => $variant['value'],
                        'unit' => $variant['unit'],
                        'normalized' => (string) preg_replace('/\s+/u', '', SearchTextBuilder::normalize($variant['value'].($variant['unit'] ?? ''))),
                        'position' => $position,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            foreach ($plan['variants'] as $position => $variant) {
                $variantId = DB::table('product_variants')->insertGetId([
                    'product_id' => $productId,
                    'sku' => $variant['sku'],
                    'is_default' => $position === 0,
                    'price' => $variant['price'],
                    'discount_price' => $variant['discount_price'],
                    'stock' => $variant['stock'],
                    'min_order_qty' => 1,
                    'is_active' => true,
                    'position' => $position,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if (isset($valueIds[$position])) {
                    DB::table('variant_option_values')->insert([
                        'product_variant_id' => $variantId,
                        'product_option_value_id' => $valueIds[$position],
                    ]);
                }
            }
        }
    }

    /**
     * Ten top-level categories, five under each, five under each of those.
     *
     * @return array<int, array{path: list<string>, leaf: bool}>
     */
    protected function categories(): array
    {
        $index = [];

        for ($a = 1; $a <= 10; $a++) {
            $root = Category::query()->create(['name' => "Department {$a}", 'slug' => "department-{$a}", 'vat_rate_bp' => 1500]);
            $index[$root->id] = ['path' => [$root->name], 'leaf' => false];

            for ($b = 1; $b <= 5; $b++) {
                $mid = new Category(['name' => "Aisle {$a}.{$b}"]);
                $mid->slug = "aisle-{$a}-{$b}";
                $mid->appendToNode($root)->save();
                $index[$mid->id] = ['path' => [$root->name, $mid->name], 'leaf' => false];

                for ($c = 1; $c <= 5; $c++) {
                    $leaf = new Category(['name' => "Shelf {$a}.{$b}.{$c}"]);
                    $leaf->slug = "shelf-{$a}-{$b}-{$c}";
                    $leaf->appendToNode($mid)->save();
                    $index[$leaf->id] = ['path' => [$root->name, $mid->name, $leaf->name], 'leaf' => true];
                }
            }
        }

        return $index;
    }

    /**
     * @return array<int, string> id => name
     */
    protected function brands(): array
    {
        $now = now();

        DB::table('brands')->insert(array_map(static fn (int $n): array => [
            'name' => "Brand {$n}",
            'slug' => "brand-{$n}",
            'is_active' => true,
            'sort_order' => $n,
            'created_at' => $now,
            'updated_at' => $now,
        ], range(1, 150)));

        return DB::table('brands')->where('slug', 'like', 'brand-%')->pluck('name', 'id')->all();
    }
}
