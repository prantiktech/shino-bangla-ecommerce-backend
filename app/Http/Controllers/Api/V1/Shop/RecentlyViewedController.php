<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\StoreWishlistItemRequest;
use App\Http\Resources\Api\V1\Catalog\ProductCardResource;
use App\Models\RecentlyViewed;
use App\Services\Catalog\ProductCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The products this customer looked at, most recent first.
 */
class RecentlyViewedController extends Controller
{
    /** How many are kept per customer. */
    protected const int KEEP = 20;

    public function __construct(protected ProductCatalog $catalog) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $ids = RecentlyViewed::query()
            ->where('user_id', $this->authenticatedUser($request)->id)
            ->orderByDesc('viewed_at')
            ->limit(self::KEEP)
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return ProductCardResource::collection($this->catalog->cards($this->catalog->visibleAmong($ids)));
    }

    /**
     * Note that the customer looked at a product. Looking again moves it to
     * the front of the list rather than adding it twice.
     */
    public function store(StoreWishlistItemRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        RecentlyViewed::query()->updateOrCreate(
            ['user_id' => $user->id, 'product_id' => $request->integer('product_id')],
            ['viewed_at' => now()],
        );

        // Keep the list short: drop anything past the newest few.
        $keep = RecentlyViewed::query()
            ->where('user_id', $user->id)
            ->orderByDesc('viewed_at')
            ->limit(self::KEEP)
            ->pluck('id');

        RecentlyViewed::query()->where('user_id', $user->id)->whereNotIn('id', $keep)->delete();

        return response()->json(null, 204);
    }
}
