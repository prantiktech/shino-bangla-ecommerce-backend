<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\Catalog\ProductRules;
use Illuminate\Http\UploadedFile;
use Tests\ApiTestCase;

/**
 * "Also show in": a product keeps one main category (VAT, breadcrumb, reports)
 * and can be listed under more.
 */
class ProductAdditionalCategoriesTest extends ApiTestCase
{
    protected function manager(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ProductsView,
            PermissionName::ProductsCreate,
            PermissionName::ProductsUpdate,
            PermissionName::ProductsDelete,
            PermissionName::CategoriesView,
            PermissionName::CategoriesDelete,
            PermissionName::StorefrontView,
            PermissionName::StorefrontUpdate,
        )->create());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function payload(array $overrides = []): array
    {
        static $sku = 0;

        return $overrides + [
            'name' => 'Fire Blanket',
            'category_id' => Category::factory()->create()->id,
            'status' => 'active',
            'option_type_id' => null,
            'variants' => [['sku' => 'FB-'.++$sku, 'price' => 150000, 'stock' => 20]],
        ];
    }

    public function test_extra_categories_are_saved_in_order_without_the_main_one(): void
    {
        $main = Category::factory()->create();
        [$kitchen, $office] = Category::factory()->count(2)->create()->all();

        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.products.store'), $this->payload([
                'category_id' => $main->id,
                'additional_category_ids' => [$office->id, $main->id, $kitchen->id],
            ]))
            ->assertCreated()
            ->assertJsonPath('data.category_id', $main->id)
            ->assertJsonPath('data.additional_category_ids', [$office->id, $kitchen->id])
            ->assertJsonPath('data.additional_categories.0.name', $office->name);
    }

    public function test_an_update_without_the_field_keeps_them_and_a_new_main_category_leaves_the_list(): void
    {
        $token = $this->manager();
        [$kitchen, $office] = Category::factory()->count(2)->create()->all();

        $product = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->payload([
            'additional_category_ids' => [$kitchen->id, $office->id],
        ]))->json('data');

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.additional_category_ids', [$kitchen->id, $office->id]);

        // Making an extra category the main one takes it off the extra list.
        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), ['category_id' => $kitchen->id])
            ->assertOk()
            ->assertJsonPath('data.category_id', $kitchen->id)
            ->assertJsonPath('data.additional_category_ids', [$office->id]);

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), ['additional_category_ids' => []])
            ->assertOk()
            ->assertJsonPath('data.additional_category_ids', []);
    }

    public function test_the_list_is_validated(): void
    {
        $token = $this->manager();
        $deleted = Category::factory()->create();
        $deleted->delete();
        $one = Category::factory()->create();

        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->payload([
            'additional_category_ids' => [$deleted->id],
        ]))->assertJsonValidationErrors(['additional_category_ids.0']);

        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->payload([
            'additional_category_ids' => [$one->id, $one->id],
        ]))->assertJsonValidationErrors(['additional_category_ids.0']);

        $tooMany = Category::factory()->count(ProductRules::MAX_ADDITIONAL_CATEGORIES + 1)->create()->modelKeys();
        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->payload([
            'additional_category_ids' => $tooMany,
        ]))->assertJsonValidationErrors(['additional_category_ids']);
    }

    public function test_the_shop_lists_it_under_every_category_once_and_counts_it_once(): void
    {
        $safety = Category::factory()->create(['name' => 'Safety', 'slug' => 'safety']);
        $blankets = Category::factory()->create(['name' => 'Blankets', 'slug' => 'blankets', 'parent_id' => $safety->id]);
        $kitchen = Category::factory()->create(['name' => 'Kitchen', 'slug' => 'kitchen']);
        $home = Category::factory()->create(['name' => 'Home', 'slug' => 'home']);

        $product = $this->withToken($this->manager())->postJson(route('api.v1.admin.products.store'), $this->payload([
            'category_id' => $home->id,
            // Linked to a parent and its child: still one product under "safety".
            'additional_category_ids' => [$kitchen->id, $safety->id, $blankets->id],
        ]))->assertCreated()->json('data');

        foreach (['home', 'kitchen', 'safety', 'blankets'] as $slug) {
            $this->getJson(route('api.v1.catalog.products.index', ['category' => $slug]))
                ->assertJsonPath('data.*.id', [$product['id']])
                ->assertJsonPath('meta.total', 1);
        }

        /** @var list<array{slug: string, product_count: int}> $roots */
        $roots = $this->getJson(route('api.v1.catalog.categories.index'))->json('data');
        $counts = array_column($roots, 'product_count', 'slug');

        $this->assertSame(1, $counts['safety']);
        $this->assertSame(1, $counts['kitchen']);
        $this->assertSame(1, $counts['home']);
    }

    public function test_vat_and_the_breadcrumb_follow_the_main_category(): void
    {
        $main = Category::factory()->create(['name' => 'Hardware', 'vat_rate_bp' => 1500]);
        $other = Category::factory()->create(['name' => 'Books', 'slug' => 'books', 'vat_rate_bp' => 0]);

        $product = $this->withToken($this->manager())->postJson(route('api.v1.admin.products.store'), $this->payload([
            'category_id' => $main->id,
            'additional_category_ids' => [$other->id],
        ]))->json('data');

        $this->getJson(route('api.v1.catalog.products.show', $product['slug']))
            ->assertOk()
            ->assertJsonPath('data.category.id', $main->id)
            ->assertJsonPath('data.breadcrumbs.*.name', ['Hardware'])
            ->assertJsonPath('data.vat_rate_bp', 1500)
            ->assertJsonPath('data.also_in', [['name' => 'Books', 'slug' => 'books']]);
    }

    public function test_a_hidden_main_category_hides_the_product_everywhere(): void
    {
        $main = Category::factory()->create(['is_active' => false]);
        $other = Category::factory()->create(['slug' => 'garden']);

        $this->withToken($this->manager())->postJson(route('api.v1.admin.products.store'), $this->payload([
            'category_id' => $main->id,
            'additional_category_ids' => [$other->id],
        ]))->assertCreated();

        $this->getJson(route('api.v1.catalog.products.index', ['category' => 'garden']))
            ->assertJsonPath('data', []);
    }

    public function test_a_category_only_linked_to_can_be_deleted_and_the_links_go(): void
    {
        $token = $this->manager();
        $linkedOnly = Category::factory()->create();

        $product = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->payload([
            'additional_category_ids' => [$linkedOnly->id],
        ]))->json('data');

        $this->withToken($token)->deleteJson(route('api.v1.admin.categories.destroy', $linkedOnly))->assertNoContent();

        $this->assertDatabaseMissing('category_product', ['category_id' => $linkedOnly->id]);
        $this->withToken($token)->getJson(route('api.v1.admin.products.show', $product['id']))
            ->assertJsonPath('data.additional_category_ids', []);

        // A main category with products still cannot be deleted.
        $this->withToken($token)->deleteJson(route('api.v1.admin.categories.destroy', $product['category_id']))
            ->assertStatus(409)
            ->assertJsonPath('code', 'CATEGORY_NOT_EMPTY');
    }

    public function test_duplicating_copies_the_links(): void
    {
        $token = $this->manager();
        $extra = Category::factory()->create();

        $original = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->payload([
            'additional_category_ids' => [$extra->id],
        ]))->json('data');

        $this->withToken($token)->postJson(route('api.v1.admin.products.duplicate', $original['id']))
            ->assertCreated()
            ->assertJsonPath('data.additional_category_ids', [$extra->id]);
    }

    public function test_back_office_filters_and_home_sections_include_linked_products(): void
    {
        $token = $this->manager();
        $garden = Category::factory()->create();

        $linked = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->payload([
            'additional_category_ids' => [$garden->id],
        ]))->json('data');
        Product::factory()->create();

        $this->withToken($token)->getJson(route('api.v1.admin.products.index', ['category_id' => $garden->id]))
            ->assertJsonPath('data.*.id', [$linked['id']])
            ->assertJsonPath('data.0.additional_categories_count', 1);

        $this->withToken($token)->postJson(route('api.v1.admin.home-sections.store'), [
            'type' => 'category',
            'title' => 'Garden',
            'settings' => ['category_id' => $garden->id],
        ])->assertCreated();

        $this->getJson(route('api.v1.catalog.home'))
            ->assertJsonPath('data.sections.0.products.*.id', [$linked['id']]);
    }

    public function test_a_spreadsheet_can_set_them_and_an_old_file_leaves_them_alone(): void
    {
        $token = $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ProductsView,
            PermissionName::ProductsCreate,
            PermissionName::ProductsUpdate,
            PermissionName::ProductsImport,
        )->create());
        $main = Category::factory()->create(['slug' => 'hardware']);
        Category::factory()->create(['slug' => 'garden']);
        Category::factory()->create(['slug' => 'kitchen']);

        $csv = "name,slug,category,status,sku,price,stock,also_in\nHose Clamp,hose-clamp,hardware,active,HC-1,12,40,\"garden, kitchen\"\n";
        $this->withToken($token)->post(route('api.v1.admin.product-imports.store'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ], ['Accept' => 'application/json'])->assertAccepted();

        $product = Product::query()->where('slug', 'hose-clamp')->sole();
        $this->assertSame($main->id, $product->category_id);
        $this->assertSame(['garden', 'kitchen'], $product->additionalCategories()->pluck('slug')->all());

        // A file without the column (made before it existed) changes nothing.
        $old = "name,slug,category,status,sku,price,stock\nHose Clamp,hose-clamp,hardware,active,HC-1,15,40\n";
        $this->withToken($token)->post(route('api.v1.admin.product-imports.store'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $old),
        ], ['Accept' => 'application/json'])->assertAccepted();

        $this->assertSame(['garden', 'kitchen'], $product->additionalCategories()->pluck('slug')->all());
    }
}
