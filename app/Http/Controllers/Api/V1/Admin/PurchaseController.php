<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StorePurchaseRequest;
use App\Http\Resources\Api\V1\Admin\PurchaseEntryResource;
use App\Models\PurchaseEntry;
use App\Services\Inventory\PurchaseRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stock received from suppliers.
 */
class PurchaseController extends Controller
{
    /**
     * Deliveries, newest first. Requires `inventory.view`. `q` searches the
     * reference number and supplier.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $purchases = PurchaseEntry::query()
            ->withCount('items')
            ->with('user:id,name')
            ->when($request->filled('q'), function ($query) use ($request): void {
                $term = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';
                $query->where(static fn ($query) => $query->where('reference_no', 'like', $term)->orWhere('supplier_name', 'like', $term));
            })
            ->latest('received_on')
            ->latest('id')
            ->paginate($this->perPage($request));

        return PurchaseEntryResource::collection($purchases);
    }

    /**
     * One delivery with its lines. Requires `inventory.view`.
     */
    public function show(PurchaseEntry $purchase): PurchaseEntryResource
    {
        return new PurchaseEntryResource($purchase->load(['items.variant.product:id,name', 'user:id,name']));
    }

    /**
     * Record a delivery; the stock is added at once. Requires
     * `inventory.receive`.
     */
    public function store(StorePurchaseRequest $request, PurchaseRecorder $recorder): JsonResponse
    {
        /** @var array{reference_no?: string|null, supplier_name?: string|null, received_on: string, note?: string|null, update_cost_price?: bool, items: list<array{variant_id: int, quantity: int, unit_cost?: int|null}>} $data */
        $data = $request->validated();

        $purchase = $recorder->record($data, $this->authenticatedUser($request));

        return PurchaseEntryResource::make($purchase->load(['items.variant.product:id,name', 'user:id,name']))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
