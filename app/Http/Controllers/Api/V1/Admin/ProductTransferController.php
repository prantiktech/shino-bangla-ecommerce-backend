<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Enums\ProductStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ImportProductsRequest;
use App\Http\Resources\Api\V1\Admin\ProductImportResource;
use App\Jobs\ImportProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImport;
use App\Services\Audit\AuditLogger;
use App\Services\Catalog\Spreadsheet\ProductExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Products in and out of spreadsheets (CSV or Excel), one row per variant,
 * prices in taka.
 */
class ProductTransferController extends Controller
{
    public function __construct(protected ProductExporter $exporter) {}

    /**
     * Upload a spreadsheet to import. Requires `products.import`. Answers
     * `202` at once; poll `GET /admin/product-imports/{id}` for the result.
     */
    public function import(ImportProductsRequest $request, AuditLogger $audit): JsonResponse
    {
        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $extension = strtolower($file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';
        $path = $file->storeAs('imports', Str::uuid()->toString().'.'.$extension, 'local');

        $uploader = $this->authenticatedUser($request);

        $import = ProductImport::query()->create([
            'original_name' => Str::limit($file->getClientOriginalName(), 250, '') ?: "import.{$extension}",
            'file_path' => (string) $path,
            'user_id' => $uploader->id,
        ]);

        $audit->record(
            ActivityLogName::Admin,
            'product_import_started',
            "Started importing products from {$import->original_name}",
            subject: $import,
            causer: $uploader,
        );

        ImportProducts::dispatch($import);

        return ProductImportResource::make($import->refresh())->response()->setStatusCode(Response::HTTP_ACCEPTED);
    }

    /**
     * How an import went. Requires `products.import`.
     */
    public function showImport(ProductImport $productImport): ProductImportResource
    {
        return new ProductImportResource($productImport);
    }

    /**
     * Download a blank spreadsheet with the columns and example rows.
     * Requires `products.import`. `format`: `xlsx` (default) or `csv`.
     */
    public function template(Request $request): BinaryFileResponse
    {
        $format = $this->format($request);
        $path = $this->exporter->template($format, $this->temporaryPath($format));

        return response()->download($path, "product-import-template.{$format}")->deleteFileAfterSend();
    }

    /**
     * Download products as a spreadsheet that can be edited and imported
     * back. Requires `products.export`. `format`: `xlsx` (default) or `csv`;
     * optional filters `status`, `category_id` (includes subcategories),
     * `brand_id`.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $format = $this->format($request);
        $status = ProductStatus::tryFrom($request->string('status')->toString());

        $products = Product::query()
            ->when($status !== null, static fn ($query) => $query->where('status', $status))
            ->when($request->filled('brand_id'), fn ($query) => $query->where('brand_id', $request->integer('brand_id')))
            ->when($request->filled('category_id'), fn ($query) => $query->whereIn(
                'category_id',
                Category::tree()->whereDescendantOrSelf($request->integer('category_id'))->select('id'),
            ));

        $path = $this->exporter->export($products, $format, $this->temporaryPath($format));

        return response()->download($path, 'products-'.now()->format('Y-m-d').".{$format}")->deleteFileAfterSend();
    }

    protected function format(Request $request): string
    {
        return $request->string('format')->toString() === 'csv' ? 'csv' : 'xlsx';
    }

    protected function temporaryPath(string $format): string
    {
        // tempnam() reserves a unique name; the writer needs it with the
        // right extension, so the placeholder file is removed first.
        $base = (string) tempnam(sys_get_temp_dir(), 'products-');
        @unlink($base);

        return $base.'.'.$format;
    }
}
