<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\RefundNotPossibleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\RefundOrderRequest;
use App\Http\Resources\Api\V1\Admin\RefundResource;
use App\Models\Order;
use App\Services\Payments\RefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sending money back through the gateway it came in by. Requires
 * `orders.refund`.
 *
 * Refunds can be partial and can be repeated, but never add up to more than
 * was paid. The gateway processes them in its own time, so a refund is
 * `processing` until it confirms otherwise.
 */
class RefundController extends Controller
{
    public function __construct(protected RefundService $refunds) {}

    /**
     * Refunds made against this order, and what is left to give back.
     */
    public function index(Order $order): AnonymousResourceCollection
    {
        return RefundResource::collection($order->refunds()->with('requestedBy:id,name')->get())
            ->additional(['meta' => ['refundable' => $this->remaining($order)]]);
    }

    /**
     * Send money back. Without `amount`, whatever is left of the payment.
     */
    public function store(RefundOrderRequest $request, Order $order): JsonResponse
    {
        $refund = $this->refunds->refund(
            $order,
            $request->filled('amount') ? $request->integer('amount') : $this->refunds->refundable($order),
            $request->string('reason')->toString(),
            $this->authenticatedUser($request),
        );

        return RefundResource::make($refund->load('requestedBy:id,name'))
            ->additional(['meta' => ['refundable' => $this->remaining($order->refresh())]])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * What is left to refund, or zero for an order nothing was paid on - the
     * screen shows the figure either way rather than an error.
     */
    protected function remaining(Order $order): int
    {
        try {
            return $this->refunds->refundable($order);
        } catch (RefundNotPossibleException) {
            return 0;
        }
    }
}
