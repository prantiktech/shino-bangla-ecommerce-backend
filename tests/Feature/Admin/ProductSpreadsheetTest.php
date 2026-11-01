<?php

namespace Tests\Feature\Admin;

use App\Enums\PermissionName;
use App\Jobs\ImportProducts;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Catalog\ProductWriter;
use App\Services\Catalog\Spreadsheet\ProductColumns;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\ApiTestCase;

class ProductSpreadsheetTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    protected function manager(): string
    {
        return $this->tokenFor(User::factory()->withPermissions(
            PermissionName::ProductsImport,
            PermissionName::ProductsExport,
        )->create());
    }

    /**
     * A CSV built from rows keyed by column name.
     *
     * @param  list<array<string, string>>  $rows
     */
    protected function csv(array $rows): UploadedFile
    {
        $lines = [implode(',', ProductColumns::HEADERS)];

        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn (string $header): string => '"'.str_replace('"', '""', $row[$header] ?? '').'"',
                ProductColumns::HEADERS,
            ));
        }

        return UploadedFile::fake()->createWithContent('products.csv', "\u{FEFF}".implode("\n", $lines));
    }

    /**
     * Upload a file and return the finished import (the queue runs inline in
     * tests).
     */
    protected function import(UploadedFile $file): ProductImport
    {
        $id = $this->withToken($this->manager())
            ->post(route('api.v1.admin.product-imports.store'), ['file' => $file], ['Accept' => 'application/json'])
            ->assertAccepted()
            ->json('data.id');

        return ProductImport::query()->where('id', $id)->sole();
    }

    public function test_a_spreadsheet_creates_products_with_sizes_in_taka(): void
    {
        Category::factory()->create(['slug' => 'fire-safety', 'name' => 'Fire Safety']);

        $import = $this->import($this->csv([
            ['name' => 'অগ্নি নির্বাপক', 'slug' => 'co2', 'category' => 'Fire Safety', 'brand' => 'Naffco', 'status' => 'active',
                'option' => 'Weight', 'value' => '2', 'unit' => 'kg', 'sku' => 'FE-2', 'price' => '3,500', 'stock' => '12', 'tags' => 'co2, office', 'featured' => 'yes'],
            ['name' => 'অগ্নি নির্বাপক', 'slug' => 'co2', 'option' => 'Weight', 'value' => '৫', 'unit' => 'kg', 'sku' => 'FE-5', 'price' => '7200.50', 'discount_price' => '6900', 'stock' => '4'],
            ['name' => 'M8 Bolt', 'category' => 'fire-safety', 'status' => 'active', 'sku' => 'BOLT-M8', 'price' => '12.5', 'stock' => '500'],
        ]));

        $this->assertSame('completed', $import->status->value);
        $this->assertSame(3, $import->total_rows);
        $this->assertSame(2, $import->products_created);
        $this->assertSame(0, $import->rows_failed, json_encode($import->errors) ?: '');

        $extinguisher = Product::query()->where('slug', 'co2')->with('variants')->sole();
        $this->assertTrue($extinguisher->is_featured);
        $this->assertSame('Naffco', $extinguisher->brand?->name, 'An unknown brand is created.');
        $this->assertSame([350000, 720050], $extinguisher->variants->pluck('price')->all());
        $this->assertSame(690000, $extinguisher->variants->get(1)?->discount_price);
        $this->assertSame(1250, ProductVariant::query()->where('sku', 'BOLT-M8')->value('price'));

        $movement = StockMovement::query()
            ->whereIn('product_variant_id', ProductVariant::query()->where('sku', 'FE-2')->select('id'))
            ->sole();
        $this->assertSame('import', $movement->type->value);
        $this->assertSame('product_import', $movement->reference_type);
    }

    public function test_rows_matched_by_sku_update_the_product_and_keep_its_other_variants(): void
    {
        $category = Category::factory()->create();
        $product = app(ProductWriter::class)->create([
            'name' => 'Extinguisher', 'category_id' => $category->id, 'option_type_id' => \App\Models\OptionType::query()->create(['name' => 'Weight'])->id,
            'variants' => [
                ['sku' => 'FE-2', 'value' => '2', 'unit' => 'kg', 'price' => 100000, 'stock' => 5],
                ['sku' => 'FE-5', 'value' => '5', 'unit' => 'kg', 'price' => 200000, 'stock' => 5],
            ],
        ]);

        $import = $this->import($this->csv([['sku' => 'FE-5', 'price' => '2500', 'stock' => '9']]));

        $this->assertSame(1, $import->products_updated, json_encode($import->errors) ?: '');
        $this->assertSame(
            [['FE-2', 100000, 5], ['FE-5', 250000, 9]],
            $product->variants()->get()->map(static fn (ProductVariant $v): array => [$v->sku, $v->price, $v->stock])->all(),
        );
    }

    public function test_bad_rows_are_reported_by_row_number_while_good_ones_go_in(): void
    {
        Category::factory()->create(['slug' => 'fasteners']);

        $import = $this->import($this->csv([
            ['name' => 'Good bolt', 'category' => 'fasteners', 'sku' => 'OK-1', 'price' => '10'],
            ['name' => 'No such category', 'category' => 'nowhere', 'sku' => 'BAD-1', 'price' => '10'],
            ['name' => 'Bad price', 'category' => 'fasteners', 'sku' => 'BAD-2', 'price' => 'ten'],
        ]));

        $this->assertSame(1, $import->products_created);
        $this->assertSame(2, $import->rows_failed);
        $this->assertSame([3, 4], array_column($import->errors ?? [], 'row'));
        $this->assertStringContainsString('Category not found', $import->errors[0]['messages'][0] ?? '');
        $this->assertTrue(ProductVariant::query()->where('sku', 'OK-1')->exists());
    }

    public function test_an_export_can_be_imported_back_unchanged(): void
    {
        Product::factory()->count(3)->withVariants(2)->create(['brand_id' => Brand::factory()]);
        $before = ProductVariant::query()->orderBy('sku')->get(['sku', 'price', 'stock'])->toArray();

        $response = $this->withToken($this->manager())->get(route('api.v1.admin.products.export', ['format' => 'xlsx']))->assertOk();
        $file = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $file);
        $path = $file->getFile()->getPathname();
        $copy = tempnam(sys_get_temp_dir(), 'roundtrip').'.xlsx';
        copy($path, $copy);

        $reader = new Reader;
        $reader->open($copy);
        $rows = 0;
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows++;
            }
        }
        $reader->close();
        $this->assertSame(7, $rows, 'A header row and one row per variant.');

        $import = $this->import(new UploadedFile($copy, 'products.xlsx', null, null, true));

        $this->assertSame(3, $import->products_updated, json_encode($import->errors) ?: '');
        $this->assertSame(0, $import->products_created);
        $this->assertSame($before, ProductVariant::query()->orderBy('sku')->get(['sku', 'price', 'stock'])->toArray());
        $this->assertSame(0, StockMovement::query()->count(), 'Unchanged stock records nothing.');
    }

    public function test_an_import_is_logged_and_its_products_are_credited_to_whoever_uploaded_it(): void
    {
        Category::factory()->create(['name' => 'Fasteners']);
        $uploader = User::factory()->withPermissions(PermissionName::ProductsImport)->create(['name' => 'Stock Keeper']);
        $file = $this->csv([['name' => 'M8 Bolt', 'category' => 'Fasteners', 'status' => 'active', 'sku' => 'BOLT-M8', 'price' => '12.5', 'stock' => '500']]);
        Storage::disk('local')->put('imports/bolts.csv', (string) file_get_contents($file->getRealPath()));

        $import = ProductImport::query()->create(['original_name' => 'bolts.csv', 'file_path' => 'imports/bolts.csv', 'user_id' => $uploader->id]);

        // Run as the queue worker runs it: nobody is signed in.
        $this->assertNull(auth()->user());
        ImportProducts::dispatchSync($import);

        $finished = Activity::query()->where('event', 'product_import_finished')->sole();
        $this->assertSame('Import of bolts.csv completed: 1 created, 0 updated, 0 rows refused', $finished->description);
        $this->assertTrue($finished->causer?->is($uploader));
        $this->assertTrue($finished->subject?->is($import));

        $created = Activity::query()->where('event', 'created')->where('subject_type', 'product')->sole();
        $this->assertTrue($created->causer?->is($uploader), 'The product the import made is credited to the uploader.');

        // Starting one from the back office is logged too.
        $this->import($file);
        $this->assertSame(1, Activity::query()->where('event', 'product_import_started')->count());
    }

    public function test_the_template_downloads(): void
    {
        $this->withToken($this->manager())
            ->get(route('api.v1.admin.product-imports.template', ['format' => 'csv']))
            ->assertOk()
            ->assertDownload('product-import-template.csv');
    }

    public function test_importing_and_exporting_need_their_permissions(): void
    {
        $token = $this->tokenFor(User::factory()->withPermissions(PermissionName::ProductsView)->create());

        $this->withToken($token)->get(route('api.v1.admin.products.export'), ['Accept' => 'application/json'])->assertForbidden();
        $this->withToken($token)
            ->post(route('api.v1.admin.product-imports.store'), ['file' => $this->csv([])], ['Accept' => 'application/json'])
            ->assertForbidden();
    }
}
