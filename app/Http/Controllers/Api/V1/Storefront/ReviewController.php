<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Enums\ReviewSource;
use App\Exceptions\ReviewExistsException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Storefront\StoreReviewRequest;
use App\Http\Requests\Api\V1\Storefront\UpdateReviewRequest;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Http\Resources\Api\V1\Storefront\ReviewResource;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Services\Media\MediaAttacher;
use App\Services\Reviews\RatingAggregator;
use App\Services\Reviews\ReviewEligibility;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Reviews: reading them on a product page, and writing your own.
 *
 * Only somebody who has actually received the product may review it, and
 * nothing appears on the shop until an administrator has read it. A review may
 * be stars alone - not everybody wants to write.
 */
class ReviewController extends Controller
{
    public function __construct(
        protected ReviewEligibility $eligibility,
        protected RatingAggregator $ratings,
    ) {}

    /**
     * The reviews shown on a product page, newest first, with the breakdown
     * of how many gave each number of stars.
     *
     * `rating` filters to one star count; `with_photos=1` to reviews that have
     * pictures.
     */
    public function index(Request $request, string $slug): AnonymousResourceCollection
    {
        $product = Product::query()->where('slug', $slug)->first() ?? throw new NotFoundHttpException;

        $query = Review::query()
            ->visible()
            ->where('product_id', $product->id)
            ->with(['author:id,name', 'photos']);

        if ($request->filled('rating')) {
            $query->where('rating', $request->integer('rating'));
        }

        if ($request->boolean('with_photos')) {
            $query->whereHas('photos');
        }

        $reviews = $query->orderByDesc('approved_at')->orderByDesc('id')->paginate($this->perPage($request));

        return ReviewResource::collection($reviews)->additional(['meta' => ['summary' => $this->summary($product->id)]]);
    }

    /**
     * What this customer could still write about: delivered lines they have
     * not reviewed yet.
     */
    public function reviewable(Request $request): CatalogArrayResource
    {
        $items = $this->eligibility->pendingFor($this->authenticatedUser($request));

        return new CatalogArrayResource($items->map(static fn (OrderItem $item): array => [
            'order_number' => $item->order?->number,
            'order_id' => $item->order_id,
            'delivered_at' => $item->order?->delivered_at,
            'product_id' => $item->product_id,
            'name' => $item->product_name,
            'slug' => $item->product?->slug,
            'image' => $item->image_url,
        ])->all());
    }

    /**
     * The customer's own reviews, approved or not.
     */
    public function mine(Request $request): AnonymousResourceCollection
    {
        $reviews = Review::query()
            ->where('user_id', $this->authenticatedUser($request)->id)
            ->with(['product:id,name,slug', 'photos'])
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return ReviewResource::collection($reviews);
    }

    /**
     * Write a review of any product on sale, once. It is held for approval,
     * so it will not appear at once.
     *
     * A second review of the same product is refused with `REVIEW_EXISTS`;
     * the customer changes their first one instead.
     */
    public function store(StoreReviewRequest $request, MediaAttacher $media): JsonResponse
    {
        $customer = $this->authenticatedUser($request);

        $product = $this->eligibility->productOnSale($request->integer('product_id'))
            ?? throw new NotFoundHttpException('That product is not on sale.');

        $existing = $this->eligibility->existing($customer, $product->id);

        if ($existing !== null) {
            throw new ReviewExistsException($existing->id);
        }

        /** @var list<int> $photoIds */
        $photoIds = array_map('intval', (array) $request->input('photo_ids', []));

        try {
            $review = DB::transaction(function () use ($request, $customer, $product, $media, $photoIds): Review {
                $review = new Review;
                $review->forceFill([
                    'product_id' => $product->id,
                    'user_id' => $customer->id,
                    'source' => ReviewSource::Customer,
                    'rating' => $request->integer('rating'),
                    'comment' => $request->filled('comment') ? $request->string('comment')->toString() : null,
                ])->save();

                if ($photoIds !== []) {
                    $media->sync($review, 'review', $photoIds, 'photo_ids');
                }

                return $review;
            });
        } catch (UniqueConstraintViolationException) {
            // Two submissions at once: the other one got there first.
            throw new ReviewExistsException((int) $this->eligibility->existing($customer, $product->id)?->id);
        }

        return ReviewResource::make($review->load(['product:id,name,slug', 'photos']))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Change a review, while it is still waiting to be looked at. Once it has
     * been approved it is the shop's copy as much as the customer's, so it
     * stops being editable.
     */
    public function update(UpdateReviewRequest $request, int $review): ReviewResource
    {
        $model = $this->own($request, $review);

        if ($model->status->isPublishable()) {
            throw new NotFoundHttpException('This review has already been published and can no longer be changed.');
        }

        $model->forceFill([
            'rating' => $request->integer('rating'),
            'comment' => $request->filled('comment') ? $request->string('comment')->toString() : null,
        ])->save();

        return new ReviewResource($model->refresh()->load(['product:id,name,slug', 'photos']));
    }

    /**
     * Take your own review back.
     */
    public function destroy(Request $request, int $review): JsonResponse
    {
        $model = $this->own($request, $review);
        $productId = $model->product_id;

        $model->delete();
        $this->ratings->refresh($productId);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * How many reviews gave each number of stars, for the bar chart on a
     * product page.
     *
     * @return array<string, mixed>
     */
    protected function summary(int $productId): array
    {
        $rows = Review::query()
            ->visible()
            ->where('product_id', $productId)
            ->toBase()
            ->selectRaw('rating, count(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $counts = [];
        $total = 0;
        $sum = 0;

        foreach ([5, 4, 3, 2, 1] as $stars) {
            $count = (int) ($rows[$stars] ?? 0);
            $counts[$stars] = $count;
            $total += $count;
            $sum += $stars * $count;
        }

        return [
            'count' => $total,
            'average' => $total === 0 ? 0.0 : round($sum / $total, 2),
            'breakdown' => $counts,
        ];
    }

    protected function own(Request $request, int $id): Review
    {
        $customer = $this->authenticatedUser($request);

        return Review::query()->whereKey($id)->where('user_id', $customer->id)->first()
            ?? throw new NotFoundHttpException;
    }
}
