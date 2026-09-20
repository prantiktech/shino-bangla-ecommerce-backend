<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreFlashSaleRequest;
use App\Http\Requests\Api\V1\Admin\UpdateFlashSaleRequest;
use App\Http\Resources\Api\V1\Admin\FlashSaleResource;
use App\Models\FlashSale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Time-limited sale prices.
 */
class FlashSaleController extends Controller
{
    /**
     * Sales, newest first. Requires `discounts.view`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $sales = FlashSale::query()
            ->withCount('items')
            ->when($request->boolean('running'), fn ($query) => $query->running())
            ->latest('starts_at')
            ->paginate($this->perPage($request));

        return FlashSaleResource::collection($sales);
    }

    /**
     * One sale with the variants it prices. Requires `discounts.view`.
     */
    public function show(FlashSale $flashSale): FlashSaleResource
    {
        return new FlashSaleResource($flashSale->load('items.variant:id,sku,price')->loadCount('items'));
    }

    /**
     * Create a sale. Requires `discounts.create`. It starts pricing
     * automatically at `starts_at` and stops at `ends_at`.
     */
    public function store(StoreFlashSaleRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $sale = $this->save(new FlashSale, $data);

        return FlashSaleResource::make($sale->load('items.variant:id,sku,price'))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Edit a sale. Requires `discounts.update`. Sending `items` replaces the
     * whole list.
     */
    public function update(UpdateFlashSaleRequest $request, FlashSale $flashSale): FlashSaleResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        return new FlashSaleResource($this->save($flashSale, $data)->load('items.variant:id,sku,price'));
    }

    /**
     * Delete a sale. Requires `discounts.delete`. Prices go back to normal at
     * once.
     */
    public function destroy(FlashSale $flashSale): JsonResponse
    {
        $flashSale->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function save(FlashSale $sale, array $data): FlashSale
    {
        return DB::transaction(function () use ($sale, $data): FlashSale {
            $sale->fill(Arr::only($data, ['title', 'starts_at', 'ends_at', 'is_active']))->save();

            if (array_key_exists('items', $data)) {
                $sale->items()->delete();

                foreach ((array) $data['items'] as $item) {
                    $sale->items()->create([
                        'product_variant_id' => $item['variant_id'],
                        'sale_price' => $item['sale_price'],
                    ]);
                }

                // The prices a sale sets are cached; changing them must show
                // on the storefront at once.
                $sale->touch();
            }

            return $sale->refresh();
        });
    }
}
