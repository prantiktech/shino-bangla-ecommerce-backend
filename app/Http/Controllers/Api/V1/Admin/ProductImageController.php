<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\BulkProductImagesRequest;
use App\Services\Catalog\BulkImageUploader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;

class ProductImageController extends Controller
{
    /**
     * Upload up to 20 product images at once, each named after a SKU:
     * `SKU.jpg` for the main image, `SKU_2.jpg`, `SKU_3.jpg`... for the
     * gallery. Requires `products.update` and `media.upload`. Each file's
     * result is reported separately.
     */
    public function bulk(BulkProductImagesRequest $request, BulkImageUploader $uploader): JsonResponse
    {
        $files = array_values(array_filter(
            (array) $request->file('files'),
            static fn (mixed $file): bool => $file instanceof UploadedFile,
        ));

        return response()->json(['data' => $uploader->upload($files, $this->authenticatedUser($request))]);
    }
}
