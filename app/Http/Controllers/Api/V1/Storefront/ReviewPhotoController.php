<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Storefront\StoreReviewPhotoRequest;
use App\Http\Resources\Api\V1\ImageResource;
use App\Services\Media\MediaLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pictures customers send with their reviews.
 *
 * Separate from the back office upload endpoint, which needs `media.upload`:
 * this one is open to any signed-in customer, so it is rate limited and the
 * image is only of use once it is attached to a review the customer is
 * actually allowed to write. Anything nobody claims within a day is deleted.
 */
class ReviewPhotoController extends Controller
{
    public function __construct(protected MediaLibrary $library) {}

    public function store(StoreReviewPhotoRequest $request): JsonResponse
    {
        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $media = $this->library->upload($file, $this->authenticatedUser($request));

        return response()
            ->json(['data' => ['id' => $media->id] + (new ImageResource($media))->resolve()])
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
