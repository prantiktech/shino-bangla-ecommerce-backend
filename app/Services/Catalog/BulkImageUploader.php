<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Media\MediaAttacher;
use App\Services\Media\MediaLibrary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Attaches many product images at once, matched to products by file name.
 *
 * Name each file after a SKU:
 * - `FE-CO2-5.jpg` (or `FE-CO2-5_1.jpg`) becomes the main image - of the
 *   product, when the SKU is its default variant, otherwise of that variant;
 * - `FE-CO2-5_2.jpg`, `_3`... are added to the product's gallery in order.
 *
 * Each file succeeds or fails on its own; the result says which.
 */
class BulkImageUploader
{
    public function __construct(
        protected MediaLibrary $library,
        protected MediaAttacher $attacher,
    ) {}

    /**
     * @param  list<UploadedFile>  $files
     * @return list<array{file: string, status: string, message: string}>
     */
    public function upload(array $files, User $uploader): array
    {
        $results = [];

        foreach ($files as $file) {
            $name = $file->getClientOriginalName();

            if (preg_match('/^(.+?)(?:_(\d+))?\.[A-Za-z0-9]+$/', $name, $matches) !== 1) {
                $results[] = ['file' => $name, 'status' => 'skipped', 'message' => 'Name the file after a SKU, e.g. FE-CO2-5.jpg or FE-CO2-5_2.jpg.'];

                continue;
            }

            $variant = ProductVariant::query()->whereRaw('lower(sku) = ?', [mb_strtolower($matches[1])])->with('product')->first();

            if ($variant === null || $variant->product === null) {
                $results[] = ['file' => $name, 'status' => 'skipped', 'message' => "No product has the SKU {$matches[1]}."];

                continue;
            }

            try {
                $results[] = ['file' => $name, 'status' => 'attached', 'message' => $this->attach($file, $variant, $variant->product, (int) ($matches[2] ?? 1), $uploader)];
            } catch (Throwable $exception) {
                report($exception);
                $results[] = ['file' => $name, 'status' => 'failed', 'message' => 'The image could not be processed.'];
            }
        }

        return $results;
    }

    protected function attach(UploadedFile $file, ProductVariant $variant, Product $product, int $position, User $uploader): string
    {
        $media = $this->library->upload($file, $uploader);

        return DB::transaction(function () use ($media, $variant, $product, $position): string {
            if ($position <= 1 && $variant->is_default) {
                $this->attacher->sync($product, 'main', [$media->id], 'files');

                return "Main image of {$product->name}.";
            }

            if ($position <= 1) {
                $this->attacher->sync($variant, 'image', [$media->id], 'files');

                return "Image of {$variant->sku}.";
            }

            $gallery = $product->gallery()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $this->attacher->sync($product, 'gallery', array_values([...$gallery, $media->id]), 'files');

            return "Added to the gallery of {$product->name}.";
        });
    }
}
