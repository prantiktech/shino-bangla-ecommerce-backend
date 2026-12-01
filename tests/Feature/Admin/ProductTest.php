<?php

namespace Tests\Feature\Admin;

use App\Enums\CacheNamespace;
use App\Enums\PermissionName;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Media;
use App\Models\OptionType;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Cache\CacheVersion;
use App\Services\Catalog\ProductSummaryRefresher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\ApiTestCase;

class ProductTest extends ApiTestCase
{
    protected function manager(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ProductsView,
            PermissionName::ProductsCreate,
            PermissionName::ProductsUpdate,
            PermissionName::ProductsDelete,
        )->create());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function singleForm(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'M8 Hex Bolt',
            'category_id' => Category::factory()->create()->id,
            'status' => 'active',
            'option_type_id' => null,
            'variants' => [
                ['sku' => 'BOLT-M8', 'price' => 1250, 'stock' => 500],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function inSizes(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'CO2 Fire Extinguisher',
            'category_id' => Category::factory()->create()->id,
            'status' => 'active',
            'option_type_id' => OptionType::query()->firstOrCreate(['name' => 'Weight'])->id,
            'variants' => [
                ['sku' => 'FE-CO2-2', 'value' => '2', 'unit' => 'kg', 'price' => 350000, 'stock' => 12],
                ['sku' => 'FE-CO2-5', 'value' => '5', 'unit' => 'kg', 'price' => 720000, 'discount_price' => 690000, 'stock' => 0],
            ],
        ];
    }

    public function test_a_product_sold_in_one_form_has_a_single_default_variant(): void
    {
        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.products.store'), $this->singleForm())
            ->assertCreated()
            ->assertJsonPath('data.slug', 'm8-hex-bolt')
            ->assertJsonPath('data.option_type_id', null)
            ->assertJsonCount(1, 'data.variants')
            ->assertJsonPath('data.variants.0.is_default', true)
            ->assertJsonPath('data.variants.0.label', null)
            ->assertJsonPath('data.min_price', 1250)
            ->assertJsonPath('data.max_price', 1250)
            ->assertJsonPath('data.in_stock', true);

        $this->assertNotNull(Product::query()->sole()->published_at);
    }

    public function test_a_product_sold_in_sizes_has_a_variant_per_size(): void
    {
        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.products.store'), $this->inSizes())
            ->assertCreated()
            ->assertJsonPath('data.option_name', 'Weight')
            ->assertJsonPath('data.variants.*.label', ['2 kg', '5 kg'])
            ->assertJsonPath('data.variants.*.is_default', [true, false])
            // The price range is what a shopper pays: the discount counts.
            ->assertJsonPath('data.min_price', 350000)
            ->assertJsonPath('data.max_price', 690000)
            ->assertJsonPath('data.in_stock', true);
    }

    public function test_a_product_without_options_cannot_have_several_variants(): void
    {
        $payload = $this->singleForm();
        $payload['variants'][] = ['sku' => 'BOLT-M8-B', 'price' => 1300];

        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.products.store'), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variants']);
    }

    public function test_sizes_must_be_distinct_and_carry_a_value(): void
    {
        $token = $this->manager();

        $duplicate = $this->inSizes();
        $duplicate['variants'][1]['value'] = '২';
        $duplicate['variants'][1]['unit'] = 'KG';

        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $duplicate)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variants.1.value']);

        $missing = $this->inSizes();
        unset($missing['variants'][0]['value']);

        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $missing)
            ->assertJsonValidationErrors(['variants.0.value']);
    }

    public function test_the_discount_must_be_below_the_price(): void
    {
        $payload = $this->singleForm();
        $payload['variants'][0]['discount_price'] = 1250;

        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.products.store'), $payload)
            ->assertJsonValidationErrors(['variants.0.discount_price']);
    }

    public function test_skus_are_unique_but_a_deleted_products_skus_are_free_again(): void
    {
        $token = $this->manager();

        $id = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm())->json('data.id');

        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm(['name' => 'Another']))
            ->assertJsonValidationErrors(['variants.0.sku']);

        $this->withToken($token)->deleteJson(route('api.v1.admin.products.destroy', $id))->assertNoContent();

        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm(['name' => 'Another']))
            ->assertCreated();
    }

    public function test_editing_variants_keeps_listed_ones_adds_new_ones_and_deletes_the_rest(): void
    {
        $token = $this->manager();
        $created = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->inSizes())->json('data');
        [$small, $large] = $created['variants'];

        $this->withToken($token)
            ->putJson(route('api.v1.admin.products.update', $created['id']), [
                'option_type_id' => $created['option_type_id'],
                'variants' => [
                    ['id' => $small['id'], 'sku' => 'FE-CO2-2', 'value' => '2', 'unit' => 'kg', 'price' => 360000, 'stock' => 12],
                    ['sku' => 'FE-CO2-9', 'value' => '9', 'unit' => 'kg', 'price' => 990000, 'stock' => 3],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.variants.*.label', ['2 kg', '9 kg'])
            ->assertJsonPath('data.variants.0.id', $small['id'])
            ->assertJsonPath('data.variants.0.price', 360000)
            ->assertJsonPath('data.max_price', 990000);

        $this->assertSoftDeleted('product_variants', ['id' => $large['id']]);
    }

    public function test_a_variant_of_another_product_cannot_be_edited_through_this_one(): void
    {
        $token = $this->manager();
        $mine = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm())->json('data');
        $theirs = Product::factory()->create();

        $this->withToken($token)
            ->putJson(route('api.v1.admin.products.update', $mine['id']), [
                'option_type_id' => null,
                'variants' => [['id' => $theirs->variants()->first()?->id, 'sku' => 'X-1', 'price' => 100]],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['variants.0.id']);
    }

    public function test_descriptions_are_stripped_of_script(): void
    {
        $description = $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.products.store'), $this->singleForm([
                'description' => '<p>Rated <strong>2A</strong><script>steal()</script><img src="x" onerror="steal()"><a href="javascript:steal()">x</a></p>',
            ]))
            ->assertCreated()
            ->json('data.description');

        $this->assertStringContainsString('<p>Rated <strong>2A</strong>', $description);
        $this->assertStringNotContainsString('script', $description);
        $this->assertStringNotContainsString('onerror', $description);
        $this->assertStringNotContainsString('javascript:', $description);
    }

    public function test_images_attach_in_order_and_cannot_be_taken_from_another_product(): void
    {
        $token = $this->manager();
        [$main, $first, $second] = Media::factory()->count(3)->create()->all();

        $product = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm([
            'main_image_id' => $main->id,
            'gallery_image_ids' => [$second->id, $first->id],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.main_image.id', $main->id)
            ->assertJsonPath('data.gallery.*.id', [$second->id, $first->id])
            ->json('data');

        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm([
            'name' => 'Thief',
            'variants' => [['sku' => 'OTHER', 'price' => 100]],
            'main_image_id' => $main->id,
        ]))->assertJsonValidationErrors(['main_image_id']);

        // Dropping an image from the gallery releases it.
        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), ['gallery_image_ids' => [$first->id]])
            ->assertJsonPath('data.gallery.*.id', [$first->id]);
        $this->assertNull($second->refresh()->model_id);
    }

    public function test_images_placed_in_the_description_are_kept_and_let_go_when_removed(): void
    {
        Storage::fake('public');
        $token = $this->manager();
        $inText = Media::factory()->create();
        $elsewhere = Media::factory()->create();
        $external = 'https://example.com/diagram.png';

        $product = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm([
            'description' => "<p>Before</p><img src=\"{$inText->url}\" alt=\"\"><p>After</p><img src=\"{$external}\">",
        ]))->assertCreated()->json('data');

        // The upload now belongs to the product, and the outside image stays in the text.
        $this->assertSame($product['id'], $inText->refresh()->model_id);
        $this->assertSame('description', $inText->collection);
        $this->assertStringContainsString($inText->url, $product['description']);
        $this->assertStringContainsString($external, $product['description']);

        // So the daily prune of unattached uploads leaves it alone.
        $this->travel(2)->days();
        $this->assertSame(0, Artisan::call('media:prune-unattached'));
        $this->assertNotNull(Media::query()->find($inText->id));
        $this->assertNull(Media::query()->find($elsewhere->id));

        // Taking it out of the text releases it.
        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), ['description' => '<p>Only text now</p>'])
            ->assertOk();
        $this->assertNull($inText->refresh()->model_id);
    }

    public function test_a_description_image_owned_by_another_product_is_not_taken(): void
    {
        $token = $this->manager();
        $owned = Media::factory()->create();

        $first = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm([
            'main_image_id' => $owned->id,
        ]))->assertCreated()->json('data');

        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->singleForm([
            'name' => 'Borrower',
            'variants' => [['sku' => 'BORROW', 'price' => 100]],
            'description' => "<p>Same picture</p><img src=\"{$owned->url}\">",
        ]))->assertCreated();

        $owned->refresh();
        $this->assertSame($first['id'], $owned->model_id);
        $this->assertSame('main', $owned->collection);
    }

    public function test_duplicating_makes_a_draft_copy_with_new_slug_and_skus(): void
    {
        $token = $this->manager();
        $original = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->inSizes([
            'tags' => ['co2', 'office'],
            'main_image_id' => Media::factory()->create()->id,
        ]))->json('data');

        $this->withToken($token)
            ->postJson(route('api.v1.admin.products.duplicate', $original['id']))
            ->assertCreated()
            ->assertJsonPath('data.name', 'CO2 Fire Extinguisher (copy)')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.slug', 'co2-fire-extinguisher-copy')
            ->assertJsonPath('data.variants.*.sku', ['FE-CO2-2-COPY', 'FE-CO2-5-COPY'])
            ->assertJsonPath('data.variants.*.label', ['2 kg', '5 kg'])
            ->assertJsonPath('data.tags', ['co2', 'office'])
            ->assertJsonPath('data.main_image.url', $original['main_image']['url'])
            ->assertJsonPath('data.published_at', null);
    }

    public function test_a_product_can_be_hidden_without_being_deleted(): void
    {
        $product = Product::factory()->create();

        $this->withToken($this->manager())
            ->patchJson(route('api.v1.admin.products.status', $product), ['status' => 'hidden'])
            ->assertOk()
            ->assertJsonPath('data.status', 'hidden');
    }

    public function test_related_products_cross_sells_and_upsells_are_set_in_order(): void
    {
        $product = Product::factory()->create();
        [$a, $b, $c] = Product::factory()->count(3)->create()->all();

        $this->withToken($this->manager())
            ->putJson(route('api.v1.admin.products.links', $product), [
                'related' => [$b->id, $a->id],
                'cross_sell' => [$c->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.links.related.*.id', [$b->id, $a->id])
            ->assertJsonPath('data.links.cross_sell.*.id', [$c->id])
            ->assertJsonPath('data.links.upsell', []);
    }

    public function test_deleting_a_product_hides_it_and_its_variants(): void
    {
        $product = Product::factory()->withVariants(2)->create();

        $this->withToken($this->manager())->deleteJson(route('api.v1.admin.products.destroy', $product))->assertNoContent();

        $this->assertSoftDeleted($product);
        $this->assertSame(0, ProductVariant::query()->where('product_id', $product->id)->count());
        $this->assertSame(2, ProductVariant::withTrashed()->where('product_id', $product->id)->count());
    }

    public function test_the_list_filters_by_category_including_subcategories(): void
    {
        $safety = Category::factory()->create();
        $extinguishers = Category::factory()->create(['parent_id' => $safety->id]);
        $inside = Product::factory()->create(['category_id' => $extinguishers->id]);
        Product::factory()->create();

        $this->withToken($this->manager())
            ->getJson(route('api.v1.admin.products.index', ['category_id' => $safety->id]))
            ->assertOk()
            ->assertJsonPath('data.*.id', [$inside->id]);
    }

    public function test_the_list_filters_by_status_brand_stock_and_bangla_search(): void
    {
        $brand = Brand::factory()->create();
        $bangla = Product::factory()->create(['name' => 'অগ্নি নির্বাপক ৫ কেজি', 'brand_id' => $brand->id]);
        $draft = Product::factory()->draft()->create();
        $out = Product::factory()->create();
        $out->variants()->update(['stock' => 0]);
        app(ProductSummaryRefresher::class)->refresh($out);
        $token = $this->manager();

        $this->withToken($token)->getJson(route('api.v1.admin.products.index', ['q' => 'নির্বাপক']))
            ->assertJsonPath('data.*.id', [$bangla->id]);
        // Bangla digits find ASCII ones and the other way round.
        $this->withToken($token)->getJson(route('api.v1.admin.products.index', ['q' => '5 কেজি']))
            ->assertJsonPath('data.*.id', [$bangla->id]);
        $this->withToken($token)->getJson(route('api.v1.admin.products.index', ['status' => 'draft']))
            ->assertJsonPath('data.*.id', [$draft->id]);
        $this->withToken($token)->getJson(route('api.v1.admin.products.index', ['brand_id' => $brand->id]))
            ->assertJsonPath('data.*.id', [$bangla->id]);
        $this->withToken($token)->getJson(route('api.v1.admin.products.index', ['stock' => 'out']))
            ->assertJsonPath('data.*.id', [$out->id]);
    }

    public function test_the_list_does_not_query_per_product(): void
    {
        Product::factory()->count(25)->withVariants(3)->create(['brand_id' => Brand::factory()]);
        $token = $this->manager();

        $response = $this->assertQueryCountAtMost(15, fn () => $this->withToken($token)
            ->getJson(route('api.v1.admin.products.index', ['per_page' => 25])));

        $response->assertOk()->assertJsonCount(25, 'data')->assertJsonPath('data.0.variants_count', 3);
    }

    public function test_product_edits_are_logged_and_flush_the_storefront_cache(): void
    {
        $product = Product::factory()->create(['name' => 'Old']);
        $versions = app(CacheVersion::class);
        $before = $versions->current(CacheNamespace::Catalog);

        $this->withToken($this->manager())
            ->putJson(route('api.v1.admin.products.update', $product), ['name' => 'New'])
            ->assertOk();

        $this->assertGreaterThan($before, $versions->current(CacheNamespace::Catalog));

        $activity = Activity::query()->where('subject_type', 'product')->where('event', 'updated')->latest('id')->first();
        $this->assertSame(['name' => 'Old'], $activity?->attribute_changes?->get('old'));
    }

    public function test_managing_products_requires_permission(): void
    {
        $viewer = $this->tokenFor(User::factory()->withPermissions(PermissionName::ProductsView)->create());
        $product = Product::factory()->create();

        $this->withToken($viewer)->postJson(route('api.v1.admin.products.store'), $this->singleForm())->assertForbidden();
        $this->withToken($viewer)->putJson(route('api.v1.admin.products.update', $product), ['name' => 'X'])->assertForbidden();
        $this->withToken($viewer)->deleteJson(route('api.v1.admin.products.destroy', $product))->assertForbidden();
        $this->withToken($viewer)->getJson(route('api.v1.admin.products.show', $product))->assertOk();
    }
}
