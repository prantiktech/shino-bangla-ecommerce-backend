<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\StoreWishlistItemRequest;
use App\Http\Resources\Api\V1\Catalog\ProductCardResource;
use App\Models\WishlistItem;
use App\Services\Catalog\ProductCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Products the customer saved for later. Products taken off sale stay saved
 * but are left out of the list.
 */
class WishlistController extends Controller
{
    public function __construct(protected ProductCatalog $catalog) {}

    /**
     * The saved products, newest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->authenticatedUser($request);

        $ids = WishlistItem::query()
            ->where('user_id', $user->id)
            ->latest('id')
            ->pluck('product_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return ProductCardResource::collection($this->catalog->cards($this->catalog->visibleAmong($ids)));
    }

    /**
     * Save a product. Saving one twice changes nothing.
     */
    public function store(StoreWishlistItemRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser($request);

        WishlistItem::query()->firstOrCreate([
            'user_id' => $user->id,
            'product_id' => $request->integer('product_id'),
        ]);

        return response()->json(['data' => ['product_id' => $request->integer('product_id'), 'saved' => true]], Response::HTTP_CREATED);
    }

    /**
     * Remove a product from the list.
     */
    public function destroy(Request $request, int $product): JsonResponse
    {
        WishlistItem::query()
            ->where('user_id', $this->authenticatedUser($request)->id)
            ->where('product_id', $product)
            ->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
