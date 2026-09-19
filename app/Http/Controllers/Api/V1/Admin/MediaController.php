<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreMediaRequest;
use App\Http\Resources\Api\V1\Admin\MediaResource;
use App\Models\Media;
use App\Services\Media\MediaLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Image uploads for the catalogue and storefront.
 *
 * Upload first, then send the returned `id` with the product, category or
 * banner the image belongs to. An upload nothing claims within a day is
 * deleted automatically.
 */
class MediaController extends Controller
{
    public function __construct(protected MediaLibrary $library) {}

    /**
     * Upload an image. Requires `media.upload`.
     *
     * JPEG, PNG or WebP. It is stored as resized WebP copies; the response
     * lists a link for each size.
     */
    public function store(StoreMediaRequest $request): JsonResponse
    {
        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $media = $this->library->upload(
            $file,
            $this->authenticatedUser($request),
            $request->filled('alt') ? $request->string('alt')->toString() : null,
        );

        return MediaResource::make($media)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Delete an image and all its sizes. Requires `media.delete`.
     *
     * Anything the image was attached to simply loses it.
     */
    public function destroy(Request $request, Media $media): JsonResponse
    {
        $this->library->delete($media, $this->authenticatedUser($request));

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
