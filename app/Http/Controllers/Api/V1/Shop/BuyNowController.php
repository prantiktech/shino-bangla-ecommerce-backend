<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\BuyNowQuoteRequest;
use App\Http\Requests\Api\V1\Shop\BuyNowRequest;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Http\Resources\Api\V1\Shop\OrderResource;
use App\Models\User;
use App\Services\Checkout\DraftBuilder;
use App\Services\Checkout\PlaceOrder;
use App\Services\Checkout\QuotePresenter;
use App\Services\Fraud\OrderGuard;
use App\Services\Payments\PaymentInitiator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Buy Now: one item, ordered straight from its product page.
 *
 * No account is needed. A visitor gives their name, a **mobile number** and
 * where it goes; the number is what the shop rings to confirm, what tracks the
 * order at `GET /orders/track`, and what later joins the order to an account,
 * once that account proves the number is theirs by verifying it.
 */
class BuyNowController extends Controller
{
    public function __construct(
        protected DraftBuilder $drafts,
        protected QuotePresenter $quotes,
        protected PlaceOrder $orders,
        protected PaymentInitiator $payments,
        protected OrderGuard $guard,
    ) {}

    /**
     * What this item would come to, including delivery to `district_id`.
     */
    public function quote(BuyNowQuoteRequest $request): CatalogArrayResource
    {
        $customer = $this->customer($request);

        return new CatalogArrayResource($this->quotes->present(
            $this->drafts->itemLines($request->integer('variant_id'), $request->integer('quantity')),
            $customer,
            $request->filled('coupon_code') ? $request->string('coupon_code')->toString() : null,
            $request->filled('district_id') ? $request->integer('district_id') : null,
        ));
    }

    /**
     * Place the order, after the shop's fake-order checks (see
     * {@see OrderGuard}).
     */
    public function store(BuyNowRequest $request): JsonResponse
    {
        $customer = $this->customer($request);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $draft = $this->drafts->fromItem($request, $customer, $data);

        $this->guard->check($draft, $request->filled('phone_code') ? $request->string('phone_code')->toString() : null);

        $order = $this->orders->place($draft);

        return OrderResource::make($order->load(['items', 'history']))
            ->additional(['payment' => $this->payments->tryStart($order)])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    protected function customer(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
