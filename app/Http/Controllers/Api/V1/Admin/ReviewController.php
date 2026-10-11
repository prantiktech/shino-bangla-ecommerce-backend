<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ReviewSource;
use App\Enums\ReviewStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ModerateReviewRequest;
use App\Http\Requests\Api\V1\Admin\StoreReviewRequest;
use App\Http\Requests\Api\V1\Admin\UpdateReviewRequest;
use App\Http\Resources\Api\V1\Admin\ReviewResource;
use App\Models\Review;
use App\Services\Reviews\ReviewModerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Moderating what customers write.
 *
 * Nothing reaches the shop until somebody approves it, so the default view is
 * the queue of reviews waiting. Reading needs `reviews.view`; every decision
 * needs `reviews.moderate`, and deleting one outright needs `reviews.delete`.
 *
 * Editing a customer's words is offered because the owner asked for it - to
 * take a phone number or an address out of a review, mostly. It is marked on
 * the review and the original is kept in the activity log.
 */
class ReviewController extends Controller
{
    public function __construct(protected ReviewModerator $moderator) {}

    /**
     * Reviews, newest first. `status` (default `pending`), `rating`,
     * `source` (`customer` or `store`), `product_id`, `is_hidden`,
     * `is_featured` and `q` (the text) all filter.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Review::query()->with(['author:id,name', 'creator:id,name', 'product:id,name,slug', 'photos', 'moderator:id,name']);

        $status = ReviewStatus::tryFrom($request->string('status', 'pending')->toString());

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($request->filled('rating')) {
            $query->where('rating', $request->integer('rating'));
        }

        $source = ReviewSource::tryFrom($request->string('source')->toString());

        if ($source !== null) {
            $query->where('source', $source);
        }

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->integer('product_id'));
        }

        if ($request->has('is_hidden')) {
            $query->where('is_hidden', $request->boolean('is_hidden'));
        }

        if ($request->has('is_featured')) {
            $query->where('is_featured', $request->boolean('is_featured'));
        }

        if ($request->filled('q')) {
            $query->where('comment', 'like', '%'.addcslashes($request->string('q')->toString(), '%_\\').'%');
        }

        $reviews = $query->orderByDesc('id')->paginate($this->perPage($request));

        return ReviewResource::collection($reviews)->additional(['meta' => [
            'pending' => Review::query()->where('status', ReviewStatus::Pending)->count(),
        ]]);
    }

    /**
     * Enter a review for a product from the back office. Requires
     * `reviews.create`.
     *
     * Published at once, under `reviewer_name`, and counted in the product's
     * rating. On the storefront it looks the same as a customer's review.
     */
    public function store(StoreReviewRequest $request): JsonResponse
    {
        /** @var list<int> $photoIds */
        $photoIds = array_map('intval', (array) $request->input('photo_ids', []));

        $review = $this->moderator->create(
            $this->authenticatedUser($request),
            $request->integer('product_id'),
            $request->string('reviewer_name')->trim()->toString(),
            $request->integer('rating'),
            $request->filled('comment') ? $request->string('comment')->toString() : null,
            $photoIds,
        );

        return $this->resource($review)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Review $review): ReviewResource
    {
        return new ReviewResource($review->load(['author:id,name', 'creator:id,name', 'product:id,name,slug', 'photos', 'moderator:id,name']));
    }

    /**
     * Publish a review. It counts towards the product's rating from now on.
     */
    public function approve(Request $request, Review $review): ReviewResource
    {
        return $this->resource($this->moderator->approve($review, $this->authenticatedUser($request)));
    }

    /**
     * Turn a review down. `reason` is for the shop's own records; the customer
     * sees it against their review.
     */
    public function reject(ModerateReviewRequest $request, Review $review): ReviewResource
    {
        $reason = $request->filled('reason') ? $request->string('reason')->toString() : null;

        return $this->resource($this->moderator->reject($review, $this->authenticatedUser($request), $reason));
    }

    /**
     * Take a published review down, or put it back. Reversible, unlike
     * rejecting it.
     */
    public function hide(Request $request, Review $review): ReviewResource
    {
        return $this->resource($this->moderator->setHidden($review, $this->authenticatedUser($request), true));
    }

    public function unhide(Request $request, Review $review): ReviewResource
    {
        return $this->resource($this->moderator->setHidden($review, $this->authenticatedUser($request), false));
    }

    /**
     * Put a review on the home page, or take it off. Only a review the shop
     * is actually showing can be featured.
     */
    public function feature(Request $request, Review $review): ReviewResource
    {
        return $this->resource($this->moderator->setFeatured($review, $this->authenticatedUser($request), true));
    }

    public function unfeature(Request $request, Review $review): ReviewResource
    {
        return $this->resource($this->moderator->setFeatured($review, $this->authenticatedUser($request), false));
    }

    /**
     * Change what a review says. The previous wording is kept in the activity
     * log, and the review is marked as edited by the shop.
     */
    public function update(UpdateReviewRequest $request, Review $review): ReviewResource
    {
        return $this->resource($this->moderator->edit(
            $review,
            $this->authenticatedUser($request),
            $request->filled('comment') ? $request->string('comment')->toString() : null,
            $request->filled('rating') ? $request->integer('rating') : null,
            $request->filled('reviewer_name') ? $request->string('reviewer_name')->trim()->toString() : null,
        ));
    }

    /**
     * Delete a review. Requires `reviews.delete`.
     */
    public function destroy(Request $request, Review $review): JsonResponse
    {
        $this->moderator->delete($review, $this->authenticatedUser($request));

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    protected function resource(Review $review): ReviewResource
    {
        return new ReviewResource($review->load(['author:id,name', 'creator:id,name', 'product:id,name,slug', 'photos', 'moderator:id,name']));
    }
}
