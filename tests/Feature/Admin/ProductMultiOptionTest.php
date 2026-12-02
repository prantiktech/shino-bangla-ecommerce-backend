<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Models\Category;
use App\Models\Location;
use App\Models\Media;
use App\Models\OptionType;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\ShippingZone;
use App\Models\User;
use App\Services\Catalog\ProductRules;
use Database\Seeders\BangladeshLocationSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\ApiTestCase;

/**
 * Products with several options: a nut in Red/Black x 6 mm/8 mm, each
 * combination its own variant with its own SKU, price and stock.
 */
class ProductMultiOptionTest extends ApiTestCase
{
    protected function manager(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ProductsView,
            PermissionName::ProductsCreate,
            PermissionName::ProductsUpdate,
            PermissionName::ProductsImport,
        )->create());
    }

    protected function type(string $name): int
    {
        return OptionType::query()->firstOrCreate(['name' => $name])->id;
    }

    /**
     * Red/Black x 6/8 mm, every combination priced differently.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function nut(array $overrides = []): array
    {
        $color = $this->type('Color');
        $size = $this->type('Size');

        return $overrides + [
            'name' => 'Test Nut',
            'category_id' => Category::factory()->create()->id,
            'status' => 'active',
            'options' => [
                ['option_type_id' => $color, 'values' => [['value' => 'Red'], ['value' => 'Black']]],
                ['option_type_id' => $size, 'values' => [['value' => '6', 'unit' => 'mm'], ['value' => '8', 'unit' => 'mm']]],
            ],
            'variants' => [
                ['sku' => 'NUT-R6', 'values' => [['value' => 'Red'], ['value' => '6', 'unit' => 'mm']], 'price' => 1000, 'stock' => 5],
                ['sku' => 'NUT-R8', 'values' => [['value' => 'Red'], ['value' => '8', 'unit' => 'mm']], 'price' => 1200, 'stock' => 5],
                ['sku' => 'NUT-B6', 'values' => [['value' => 'Black'], ['value' => '6', 'unit' => 'mm']], 'price' => 1100, 'stock' => 5],
                ['sku' => 'NUT-B8', 'values' => [['value' => 'Black'], ['value' => '8', 'unit' => 'mm']], 'price' => 1300, 'stock' => 0],
            ],
        ];
    }

    public function test_a_product_combines_two_options_and_reads_back(): void
    {
        $this->withToken($this->manager())
            ->postJson(route('api.v1.admin.products.store'), $this->nut())
            ->assertCreated()
            ->assertJsonPath('data.options.*.name', ['Color', 'Size'])
            ->assertJsonPath('data.options.0.values.*.value', ['Red', 'Black'])
            ->assertJsonPath('data.options.1.values.*.label', ['6 mm', '8 mm'])
            // The older fields still describe the first option.
            ->assertJsonPath('data.option_name', 'Color')
            ->assertJsonCount(4, 'data.variants')
            ->assertJsonPath('data.variants.1.label', 'Red / 8 mm')
            ->assertJsonPath('data.variants.1.value', 'Red')
            ->assertJsonPath('data.variants.1.values.1.unit', 'mm')
            ->assertJsonPath('data.variants.*.price', [1000, 1200, 1100, 1300]);
    }

    public function test_combinations_are_checked(): void
    {
        $token = $this->manager();

        $repeat = $this->nut();
        $repeat['variants'][1]['values'] = [['value' => 'Red'], ['value' => '6', 'unit' => 'MM']];
        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $repeat)
            ->assertJsonValidationErrors(['variants.1.values']);

        $missing = $this->nut();
        $missing['variants'][0]['values'] = [['value' => 'Red']];
        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $missing)
            ->assertJsonValidationErrors(['variants.0.values']);

        $unknown = $this->nut();
        $unknown['variants'][0]['values'][0] = ['value' => 'Blue'];
        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $unknown)
            ->assertJsonValidationErrors(['variants.0.values.0.value']);

        $four = $this->nut();
        foreach (['Fit', 'Grade'] as $extra) {
            $four['options'][] = ['option_type_id' => $this->type($extra), 'values' => [['value' => 'X']]];
        }
        $this->assertGreaterThan(ProductRules::MAX_OPTIONS, count($four['options']));
        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $four)
            ->assertJsonValidationErrors(['options']);

        $both = $this->nut(['option_type_id' => $this->type('Color')]);
        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $both)
            ->assertJsonValidationErrors(['option_type_id']);
    }

    public function test_an_edit_keeps_variants_and_removing_a_value_removes_its_variants(): void
    {
        $token = $this->manager();
        $product = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $this->nut())->json('data');

        // Same combinations, a new price: ids and stock stay.
        $payload = $this->nut(['category_id' => $product['category_id']]);
        foreach ($payload['variants'] as $i => $variant) {
            $payload['variants'][$i]['id'] = $product['variants'][$i]['id'];
            unset($payload['variants'][$i]['stock']);
        }
        $payload['variants'][0]['price'] = 900;

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), $payload)
            ->assertOk()
            ->assertJsonPath('data.variants.*.id', array_column($product['variants'], 'id'))
            ->assertJsonPath('data.variants.0.price', 900)
            ->assertJsonPath('data.variants.0.stock', 5);

        // Black is dropped: its two variants go, and so does the value.
        $payload['options'][0]['values'] = [['value' => 'Red']];
        $payload['variants'] = array_slice($payload['variants'], 0, 2);

        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), $payload)
            ->assertOk()
            ->assertJsonPath('data.options.0.values.*.value', ['Red'])
            ->assertJsonPath('data.variants.*.label', ['Red / 6 mm', 'Red / 8 mm']);

        $this->assertSoftDeleted('product_variants', ['sku' => 'NUT-B6']);
    }

    public function test_the_older_single_option_form_still_works_and_can_grow_a_second_option(): void
    {
        $token = $this->manager();
        $weight = $this->type('Weight');

        $product = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), [
            'name' => 'CO2 Extinguisher',
            'category_id' => Category::factory()->create()->id,
            'status' => 'active',
            'option_type_id' => $weight,
            'variants' => [
                ['sku' => 'CO2-2', 'value' => '2', 'unit' => 'kg', 'price' => 350000, 'stock' => 3],
                ['sku' => 'CO2-5', 'value' => '5', 'unit' => 'kg', 'price' => 720000, 'stock' => 1],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.options.0.name', 'Weight')
            ->assertJsonPath('data.variants.*.label', ['2 kg', '5 kg'])
            ->json('data');

        // Add a Color on top, keeping the two weights as they were.
        $color = $this->type('Color');
        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), [
            'options' => [
                ['option_type_id' => $weight, 'values' => [['value' => '2', 'unit' => 'kg'], ['value' => '5', 'unit' => 'kg']]],
                ['option_type_id' => $color, 'values' => [['value' => 'Red']]],
            ],
            'variants' => [
                ['id' => $product['variants'][0]['id'], 'sku' => 'CO2-2', 'values' => [['value' => '2', 'unit' => 'kg'], ['value' => 'Red']], 'price' => 350000],
                ['id' => $product['variants'][1]['id'], 'sku' => 'CO2-5', 'values' => [['value' => '5', 'unit' => 'kg'], ['value' => 'Red']], 'price' => 720000],
            ],
        ])->assertOk()
            ->assertJsonPath('data.variants.*.label', ['2 kg / Red', '5 kg / Red'])
            ->assertJsonPath('data.variants.0.stock', 3);
    }

    public function test_a_colour_picture_is_kept_shown_on_its_variants_and_let_go_with_the_colour(): void
    {
        Storage::fake('public');
        $token = $this->manager();
        $red = Media::factory()->create();

        $payload = $this->nut();
        $payload['options'][0]['values'][0]['image_id'] = $red->id;

        $product = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $payload)
            ->assertCreated()
            ->assertJsonPath('data.options.0.values.0.image.id', $red->id)
            ->json('data');

        // Only the first option's values may carry a picture.
        $wrong = $this->nut();
        foreach ($wrong['variants'] as $i => $variant) {
            $wrong['variants'][$i]['sku'] = 'OTHER-'.$i;
        }
        $wrong['options'][1]['values'][0]['image_id'] = Media::factory()->create()->id;
        $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $wrong)
            ->assertJsonValidationErrors(['options.1.values.0.image_id']);

        $page = $this->getJson(route('api.v1.catalog.products.show', $product['slug']))->assertOk();
        $page->assertJsonPath('data.options.*.name', ['Color', 'Size'])
            ->assertJsonPath('data.options.0.values.*.label', ['Red', 'Black'])
            ->assertJsonPath('data.variants.0.label', 'Red / 6 mm')
            ->assertJsonPath('data.variants.0.image.id', $red->id)
            ->assertJsonPath('data.variants.2.image', null);

        // One value per option, in the order of `options`: Color, then Size.
        $page->assertJsonPath('data.variants.1.choices', ['red', '8mm'])
            ->assertJsonPath('data.options.1.values.*.value', ['6mm', '8mm']);

        // Drop Red: its picture is released, then cleaned up a day later.
        $payload = $this->nut(['category_id' => $product['category_id']]);
        $payload['options'][0]['values'] = [['value' => 'Black']];
        $payload['variants'] = array_slice($payload['variants'], 2);
        $this->withToken($token)->putJson(route('api.v1.admin.products.update', $product['id']), $payload)->assertOk();

        $this->assertNull($red->refresh()->model_id);
        $this->travel(2)->days();
        $this->assertSame(0, Artisan::call('media:prune-unattached'));
        $this->assertNull(Media::query()->find($red->id));
    }

    public function test_the_shop_filters_each_option_and_the_cart_and_order_name_the_combination(): void
    {
        Notification::fake();
        $this->seed(BangladeshLocationSeeder::class);
        $zone = ShippingZone::query()->create([
            'name' => 'Everywhere', 'type' => 'inside_city', 'rate_basis' => 'flat', 'is_default' => true,
            'delivery_days_min' => 1, 'delivery_days_max' => 2,
        ]);
        $zone->rates()->create(['range_from' => 0, 'charge' => 6_000]);

        $product = $this->withToken($this->manager())->postJson(route('api.v1.admin.products.store'), $this->nut())->json('data');
        $redEight = ProductVariant::query()->where('sku', 'NUT-R8')->sole();

        $facets = $this->getJson(route('api.v1.catalog.products.facets'))->assertOk()->json('data.options');
        $this->assertSame(['Color', 'Size'], array_column($facets, 'name'));

        $this->getJson(route('api.v1.catalog.products.index', ['option' => [$product['options'][0]['option_type_id'] => ['black']]]))
            ->assertJsonPath('data.*.id', [$product['id']]);

        $this->postJson(route('api.v1.cart.items.store'), ['variant_id' => $redEight->id, 'quantity' => 1])
            ->assertCreated()
            ->assertJsonPath('data.items.0.label', 'Red / 8 mm');

        $district = Location::query()->where('level', 'district')->where('name', 'Dhaka')->sole();
        $this->postJson(route('api.v1.buy-now.store'), [
            'variant_id' => $redEight->id,
            'quantity' => 1,
            'name' => 'Rafi Ahmed',
            'phone' => '01712345678',
            'address' => ['name' => 'Rafi Ahmed', 'phone' => '01712345678', 'line1' => 'House 12', 'district_id' => $district->id],
            'payment_method' => 'cod',
        ])->assertCreated();

        $this->assertSame('Red / 8 mm', OrderItem::query()->sole()->variant_label);
    }

    public function test_duplicating_copies_every_option_and_combination(): void
    {
        $token = $this->manager();
        $payload = $this->nut();
        $payload['options'][0]['values'][0]['image_id'] = Media::factory()->create()->id;
        $original = $this->withToken($token)->postJson(route('api.v1.admin.products.store'), $payload)->json('data');

        $this->withToken($token)->postJson(route('api.v1.admin.products.duplicate', $original['id']))
            ->assertCreated()
            ->assertJsonPath('data.options.*.name', ['Color', 'Size'])
            ->assertJsonPath('data.variants.*.label', ['Red / 6 mm', 'Red / 8 mm', 'Black / 6 mm', 'Black / 8 mm'])
            ->assertJsonPath('data.options.0.values.0.image.url', $original['options'][0]['values'][0]['image']['url']);
    }

    public function test_a_spreadsheet_round_trips_two_options(): void
    {
        $token = $this->manager();
        Category::factory()->create(['slug' => 'hardware']);

        $csv = "name,slug,category,status,option,value,unit,option_2,value_2,unit_2,sku,price,stock\n"
            ."Wing Nut,wing-nut,hardware,active,Color,Red,,Size,6,mm,WN-R6,10,5\n"
            ."Wing Nut,wing-nut,hardware,active,Color,Red,,Size,8,mm,WN-R8,12,5\n"
            ."Wing Nut,wing-nut,hardware,active,Color,Black,,Size,6,mm,WN-B6,11,5\n";

        $this->withToken($token)->post(route('api.v1.admin.product-imports.store'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ], ['Accept' => 'application/json'])->assertAccepted();

        $product = Product::query()->where('slug', 'wing-nut')->with(['options.optionType', 'variants.optionValues'])->sole();
        $this->assertSame(['Color', 'Size'], $product->options->map(static fn ($option) => $option->optionType?->name)->all());
        $this->assertSame(['Red / 6 mm', 'Red / 8 mm', 'Black / 6 mm'], $product->variants->map(static fn ($variant) => $variant->optionLabel())->all());
        // Red, Black, 6 mm and 8 mm: each value stored once, however many rows use it.
        $this->assertSame(4, ProductOptionValue::query()->whereIn('product_option_id', $product->options->modelKeys())->count());

        // A later file that only changes a price keeps both options.
        $update = "name,slug,category,status,sku,price\nWing Nut,wing-nut,hardware,active,WN-R8,15\n";
        $this->withToken($token)->post(route('api.v1.admin.product-imports.store'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $update),
        ], ['Accept' => 'application/json'])->assertAccepted();

        $variant = ProductVariant::query()->where('sku', 'WN-R8')->with('optionValues')->sole();
        $this->assertSame(1500, $variant->price);
        $this->assertSame('Red / 8 mm', $variant->optionLabel());
    }
}
