<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\RecordIncompleteOrderRequest;
use App\Http\Resources\Api\V1\Shop\IncompleteOrderResource;
use App\Models\User;
use App\Services\IncompleteOrders\IncompleteOrderService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A cart or Buy Now form the customer has not ordered yet, reported by the
 * frontend so the shop can ring them if they never do.
 *
 * Call it whenever a signed-in customer's cart changes, and whenever a
 * visitor has typed their mobile number at checkout or on Buy Now - and again
 * as they change things. Each customer has one record per `source`, which
 * every call updates; placing the order closes it.
 */
class IncompleteOrderController extends Controller
{
    public function __construct(protected IncompleteOrderService $service) {}

    /**
     * Record what the customer has now: 201 when this started a record, 200
     * when it updated one, 204 when `items` was empty and the record (if any)
     * was removed.
     */
    public function store(RecordIncompleteOrderRequest $request): JsonResponse
    {
        $user = $request->user();
        $customer = $user instanceof User ? $user : null;
        $items = $request->items();

        if ($items === []) {
            $this->service->forget($request->source(), $customer, $request->phone());

            return response()->json(null, Response::HTTP_NO_CONTENT);
        }

        $record = $this->service->record($request->source(), $customer, $request->details(), $items);

        return IncompleteOrderResource::make($record->load('items'))
            ->response()
            ->setStatusCode($record->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }
}
