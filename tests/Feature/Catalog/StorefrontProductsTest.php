<?php

namespace Tests\Feature\Catalog;

use App\Enums\ProductLinkType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OptionType;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Catalog\ProductSummaryRefresher;
use App\Services\Catalog\ProductWriter;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

class StorefrontProductsTest extends ApiTestCase
{
    /**
     * A product sold in weights, through the same writer the back office uses.
     *
     * @param  array<string, mixed>  $overrides
     * @param  list<array<string, mixed>>|null  $variants
     */
    protected function sized(array $overrides = [], ?array $variants = null): Product
    {
        static $sku = 0;

        return app(ProductWriter::class)->create($overrides + [
            'name' => 'CO2 Extinguisher',
            'category_id' => Category::factory()->create()->id,
            'status' => 'active',
            'option_type_id' => OptionType::query()->firstOrCreate(['name' => 'Weight'])->id,
            'variants' => $variants ?? [
                ['sku' => 'S'.++$sku, 'value' => '2', 'unit' => 'kg', 'price' => 350000, 'stock' => 10],
                ['sku' => 'S'.++$sku, 'value' => '5', 'unit' => 'kg', 'price' => 720000, 'discount_price' => 648000, 'stock' => 2],
            ],
        ]);
    }

    public function test_only_visible_products_are_listed(): void
    {
        $visible = Product::factory()->create();
        Product::factory()->draft()->create();
        Product::factory()->hidden()->create();
        Product::factory()->create()->delete();

        $offCategory = Category::factory()->create(['is_active' => false]);
        Product::factory()->create(['category_id' => $offCategory->id]);

        $offParent = Category::factory()->create(['is_active' => false]);
        $childOfOff = Category::factory()->create(['parent_id' => $offParent->id]);
        Product::factory()->create(['category_id' => $childOfOff->id]);

        Product::factory()->create(['brand_id' => Brand::factory()->create(['is_active' => false])->id]);

        $this->getJson(route('api.v1.catalog.products.index'))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$visible->id])
            ->assertJsonPath('meta.total', 1);
    }

    public function test_a_card_shows_the_price_range_and_the_best_saving(): void
    {
        $this->sized();

        $this->getJson(route('api.v1.catalog.products.index'))
            ->assertJsonPath('data.0.price.min', 350000)
            ->assertJsonPath('data.0.price.max', 648000)
            ->assertJsonPath('data.0.price.compare_at', null)
            ->assertJsonPath('data.0.price.discount_percent', 10)
            ->assertJsonPath('data.0.has_options', true)
            ->assertJsonPath('data.0.in_stock', true);
    }

    public function test_the_category_filter_includes_subcategories(): void
    {
        $safety = Category::factory()->create(['slug' => 'fire-safety']);
        $co2 = Category::factory()->create(['parent_id' => $safety->id]);
        $inside = Product::factory()->create(['category_id' => $co2->id]);
        Product::factory()->create();

        $this->getJson(route('api.v1.catalog.products.index', ['category' => 'fire-safety']))
            ->assertJsonPath('data.*.id', [$inside->id]);

        $this->getJson(route('api.v1.catalog.products.index', ['category' => 'no-such-category']))
            ->assertJsonPath('data', []);
    }

    public function test_filters_combine(): void
    {
        $naffco = Brand::factory()->create(['slug' => 'naffco']);
        $cheapInStock = Product::factory()->create(['brand_id' => $naffco->id]);
        $cheapInStock->variants()->update(['price' => 1000, 'stock' => 5]);
        $expensive = Product::factory()->create(['brand_id' => $naffco->id]);
        $expensive->variants()->update(['price' => 900000, 'stock' => 5]);
        $soldOut = Product::factory()->create(['brand_id' => $naffco->id]);
        $soldOut->variants()->update(['price' => 1000, 'stock' => 0]);
        Product::factory()->create();

        foreach ([$cheapInStock, $expensive, $soldOut] as $product) {
            app(ProductSummaryRefresher::class)->refresh($product);
        }

        $this->getJson(route('api.v1.catalog.products.index', [
            'brand' => 'naffco',
            'price_max' => 5000,
            'in_stock' => 1,
        ]))->assertJsonPath('data.*.id', [$cheapInStock->id]);
    }

    public function test_the_option_filter_matches_sizes_however_they_are_written(): void
    {
        $product = $this->sized();
        $this->sized(['name' => 'Other'], [['sku' => 'OTHER-2', 'value' => '2', 'unit' => 'kg', 'price' => 100]]);
        $typeId = OptionType::query()->where('name', 'Weight')->value('id');

        $this->getJson('/api/v1/products?option['.$typeId.'][]=5 KG')
            ->assertJsonPath('data.*.id', [$product->id]);

        $this->getJson('/api/v1/products?option['.$typeId.'][]=৫kg')
            ->assertJsonPath('data.*.id', [$product->id]);
    }

    public function test_on_sale_and_flag_filters(): void
    {
        $onSale = $this->sized();
        $featured = Product::factory()->create(['is_featured' => true]);

        $this->getJson(route('api.v1.catalog.products.index', ['flag' => 'on_sale']))
            ->assertJsonPath('data.*.id', [$onSale->id]);
        $this->getJson(route('api.v1.catalog.products.index', ['flag' => 'featured']))
            ->assertJsonPath('data.*.id', [$featured->id]);
    }

    public function test_search_finds_bangla_names_and_bangla_digits(): void
    {
        $extinguisher = Product::factory()->create(['name' => 'অগ্নি নির্বাপক ৫ কেজি']);
        app(ProductSummaryRefresher::class)->refresh($extinguisher);
        Product::factory()->create(['name' => 'Hex bolt']);

        $this->getJson(route('api.v1.catalog.products.index', ['q' => 'নির্বাপক']))
            ->assertJsonPath('data.*.id', [$extinguisher->id]);
        $this->getJson(route('api.v1.catalog.products.index', ['q' => 'অগ্নি 5']))
            ->assertJsonPath('data.*.id', [$extinguisher->id]);
        $this->getJson(route('api.v1.catalog.products.index', ['q' => 'bolt নির্বাপক']))
            ->assertJsonPath('data', []);
    }

    public function test_sorting_by_price(): void
    {
        $dear = Product::factory()->create();
        $dear->variants()->update(['price' => 90000]);
        $cheap = Product::factory()->create();
        $cheap->variants()->update(['price' => 1000]);
        app(ProductSummaryRefresher::class)->refresh($dear);
        app(ProductSummaryRefresher::class)->refresh($cheap);

        $this->getJson(route('api.v1.catalog.products.index', ['sort' => 'price_asc']))
            ->assertJsonPath('data.*.id', [$cheap->id, $dear->id]);
        $this->getJson(route('api.v1.catalog.products.index', ['sort' => 'price_desc']))
            ->assertJsonPath('data.*.id', [$dear->id, $cheap->id]);
    }

    public function test_the_list_is_paged_and_capped(): void
    {
        Product::factory()->count(5)->create();

        $this->getJson(route('api.v1.catalog.products.index', ['per_page' => 2, 'page' => 3]))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.last_page', 3);

        $this->getJson(route('api.v1.catalog.products.index', ['per_page' => 1000]))
            ->assertJsonPath('meta.per_page', 48);
    }

    public function test_the_list_does_not_query_per_product(): void
    {
        Product::factory()->count(24)->withVariants(3)->create(['brand_id' => Brand::factory()]);

        $this->getJson(route('api.v1.catalog.products.index'))->assertOk();

        $this->assertQueryCountAtMost(8, fn () => $this->getJson(route('api.v1.catalog.products.index')))
            ->assertJsonCount(24, 'data');
    }

    public function test_a_product_page_prices_each_variant(): void
    {
        $product = $this->sized();

        $this->getJson(route('api.v1.catalog.products.show', $product->slug))
            ->assertOk()
            ->assertJsonPath('data.name', 'CO2 Extinguisher')
            ->assertJsonPath('data.option.name', 'Weight')
            ->assertJsonPath('data.variants.*.label', ['2 kg', '5 kg'])
            ->assertJsonPath('data.variants.0.price', 350000)
            ->assertJsonPath('data.variants.0.compare_at', null)
            ->assertJsonPath('data.variants.1.price', 648000)
            ->assertJsonPath('data.variants.1.compare_at', 720000)
            ->assertJsonPath('data.variants.1.discount_percent', 10)
            ->assertJsonPath('data.variants.1.low_stock', true)
            ->assertJsonPath('data.price', ['min' => 350000, 'max' => 648000])
            ->assertJsonMissingPath('data.variants.0.cost_price');
    }

    public function test_prices_and_stock_are_fresh_even_when_the_page_is_cached(): void
    {
        $product = Product::factory()->create();
        $variant = $product->variants()->firstOrFail();

        $this->getJson(route('api.v1.catalog.products.show', $product->slug))->assertOk();

        // A sale changes stock without going through the model, so nothing
        // invalidates the cached page content.
        DB::table('product_variants')->where('id', $variant->id)->update(['stock' => 0, 'price' => 4242]);

        $this->getJson(route('api.v1.catalog.products.show', $product->slug))
            ->assertJsonPath('data.variants.0.price', 4242)
            ->assertJsonPath('data.variants.0.in_stock', false)
            ->assertJsonPath('data.in_stock', false);
    }

    public function test_a_product_page_is_one_query_once_its_content_is_cached(): void
    {
        $product = $this->sized();
        $this->getJson(route('api.v1.catalog.products.show', $product->slug))->assertOk();

        $this->assertQueryCountAtMost(2, fn () => $this->getJson(route('api.v1.catalog.products.show', $product->slug)))
            ->assertOk();
    }

    public function test_hidden_and_unknown_products_have_no_page(): void
    {
        $hidden = Product::factory()->hidden()->create();

        $this->getJson(route('api.v1.catalog.products.show', $hidden->slug))->assertNotFound();
        $this->getJson(route('api.v1.catalog.products.show', 'nothing-here'))->assertNotFound();
    }

    public function test_the_page_carries_breadcrumbs_and_the_inherited_vat_rate(): void
    {
        $safety = Category::factory()->create(['name' => 'Fire Safety', 'vat_rate_bp' => 1500]);
        $co2 = Category::factory()->create(['name' => 'CO2', 'parent_id' => $safety->id]);
        $product = Product::factory()->create(['category_id' => $co2->id]);

        $this->getJson(route('api.v1.catalog.products.show', $product->slug))
            ->assertJsonPath('data.breadcrumbs.*.name', ['Fire Safety', 'CO2'])
            ->assertJsonPath('data.vat_rate_bp', 1500);
    }

    public function test_related_products_come_in_order_with_a_fallback(): void
    {
        $category = Category::factory()->create();
        $product = Product::factory()->create(['category_id' => $category->id]);
        [$a, $b] = Product::factory()->count(2)->create()->all();
        $sameCategory = Product::factory()->create(['category_id' => $category->id]);

        $this->getJson(route('api.v1.catalog.products.related', $product->slug))
            ->assertJsonPath('data.*.id', [$sameCategory->id]);

        app(ProductWriter::class)->syncLinks($product, ProductLinkType::Related, [$b->id, $a->id]);

        $this->getJson(route('api.v1.catalog.products.related', $product->slug))
            ->assertJsonPath('data.*.id', [$b->id, $a->id]);
        $this->getJson(route('api.v1.catalog.products.related', [$product->slug, 'type' => 'upsell']))
            ->assertJsonPath('data', []);
    }

    public function test_facets_count_each_group_without_its_own_filter(): void
    {
        $naffco = Brand::factory()->create(['name' => 'Naffco', 'slug' => 'naffco']);
        $ceasefire = Brand::factory()->create(['name' => 'Ceasefire', 'slug' => 'ceasefire']);
        $this->sized(['brand_id' => $naffco->id]);
        $this->sized(['name' => 'Second', 'brand_id' => $ceasefire->id], [
            ['sku' => 'CF-2', 'value' => '2', 'unit' => 'kg', 'price' => 300000, 'stock' => 0],
        ]);

        $this->getJson(route('api.v1.catalog.products.facets', ['brand' => 'naffco']))
            ->assertOk()
            ->assertJsonPath('data.brands.*.slug', ['ceasefire', 'naffco'])
            ->assertJsonPath('data.options.0.name', 'Weight')
            ->assertJsonPath('data.options.0.values', [
                ['value' => '2kg', 'label' => '2 kg', 'count' => 1],
                ['value' => '5kg', 'label' => '5 kg', 'count' => 1],
            ])
            ->assertJsonPath('data.in_stock', 1);
    }

    public function test_live_search_suggests_products_categories_and_brands(): void
    {
        Category::factory()->create(['name' => 'Fire Extinguishers']);
        $product = Product::factory()->create(['name' => 'Fire blanket']);
        app(ProductSummaryRefresher::class)->refresh($product);

        $this->getJson(route('api.v1.catalog.products.suggest', ['q' => 'fire']))
            ->assertOk()
            ->assertJsonPath('data.products.0.name', 'Fire blanket')
            ->assertJsonPath('data.categories.0.name', 'Fire Extinguishers');

        $this->getJson(route('api.v1.catalog.products.suggest', ['q' => 'f']))
            ->assertJsonPath('data.products', []);
    }

    public function test_anonymous_visitors_may_cache_the_catalogue_but_signed_in_shoppers_may_not(): void
    {
        Product::factory()->create();

        $anonymous = $this->getJson(route('api.v1.catalog.products.index'));
        $this->assertStringContainsString('public', (string) $anonymous->headers->get('Cache-Control'));

        $signedIn = $this->withToken($this->tokenFor(User::factory()->customer()->create()))
            ->getJson(route('api.v1.catalog.products.index'));
        $this->assertStringContainsString('no-store', (string) $signedIn->headers->get('Cache-Control'));
    }

    public function test_the_catalogue_has_its_own_rate_limit_above_the_general_one(): void
    {
        config(['security.rate_limits.api' => 3, 'security.rate_limits.guest' => 3, 'security.rate_limits.catalog' => 5]);

        for ($request = 0; $request < 5; $request++) {
            $this->getJson(route('api.v1.catalog.categories.index'))->assertOk();
        }

        $this->getJson(route('api.v1.catalog.categories.index'))
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    }

    public function test_storefront_code_never_reads_price_columns_directly(): void
    {
        $storefront = array_merge(
            glob(app_path('Http/Controllers/Api/V1/Catalog/*.php')) ?: [],
            glob(app_path('Http/Resources/Api/V1/Catalog/*.php')) ?: [],
            [app_path('Services/Catalog/ProductPage.php'), app_path('Services/Catalog/ProductCatalog.php')],
        );

        foreach ($storefront as $file) {
            $code = (string) file_get_contents($file);

            $this->assertDoesNotMatchRegularExpression(
                '/->(price|discount_price|cost_price)\b/',
                $code,
                basename($file).' reads a price column; ask PricingService instead.',
            );
        }
    }

    public function test_deleted_variants_leave_the_page(): void
    {
        $product = $this->sized();
        ProductVariant::query()->where('product_id', $product->id)->where('is_default', false)->firstOrFail()->delete();

        $this->getJson(route('api.v1.catalog.products.show', $product->slug))
            ->assertJsonCount(1, 'data.variants');
    }

    /**
     * The test suite's array cache never serialises anything, so a cached
     * object that the real cache would refuse to read back goes unnoticed.
     * Running the storefront twice through the database cache catches it.
     */
    public function test_the_storefront_works_through_a_real_serialising_cache(): void
    {
        config(['cache.default' => 'database']);
        $product = $this->sized(['brand_id' => Brand::factory()->create()->id]);

        foreach ([1, 2] as $pass) {
            $this->getJson(route('api.v1.catalog.categories.index'))->assertOk();
            $this->getJson(route('api.v1.catalog.brands.index'))->assertOk();
            $this->getJson(route('api.v1.catalog.products.index'))->assertOk()->assertJsonPath('data.0.id', $product->id);
            $this->getJson(route('api.v1.catalog.products.facets'))->assertOk();
            $this->getJson(route('api.v1.catalog.products.show', $product->slug))->assertOk()->assertJsonPath('data.variants.0.price', 350000);
            $this->getJson(route('api.v1.settings.public'))->assertOk();
        }
    }
}
