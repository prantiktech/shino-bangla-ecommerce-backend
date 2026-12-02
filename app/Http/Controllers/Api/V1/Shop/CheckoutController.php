<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Exceptions\EmptyCartException;
use App\Exceptions\IdempotencyConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\CheckoutQuoteRequest;
use App\Http\Requests\Api\V1\Shop\CheckoutRequest;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Http\Resources\Api\V1\Shop\OrderResource;
use App\Models\Cart;
use App\Models\Order;
use App\Models\User;
use App\Services\Cart\CartResolver;
use App\Services\Checkout\DraftBuilder;
use App\Services\Checkout\PlaceOrder;
use App\Services\Checkout\QuotePresenter;
use App\Services\Fraud\OrderGuard;
use App\Services\Payments\PaymentInitiator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turning the cart into an order, signed in or not. A visitor's cart is the
 * one in `X-Cart-Token`; like Buy Now, they give a name, a mobile number and
 * the address (owner's decision, 2026-11-30).
 *
 * Send an `Idempotency-Key` header with the order: if the connection drops and
 * the app retries, the same key returns the order already placed instead of
 * placing a second one.
 */
class CheckoutController extends Controller
{
    public function __construct(
        protected CartResolver $carts,
        protected DraftBuilder $drafts,
        protected QuotePresenter $quotes,
        protected PlaceOrder $orders,
        protected PaymentInitiator $payments,
        protected OrderGuard $guard,
    ) {}

    /**
     * What the cart would come to: lines, discount, VAT, delivery and the
     * total, with the ways of paying on offer. Nothing is written.
     */
    public function quote(CheckoutQuoteRequest $request): CatalogArrayResource
    {
        $customer = $this->customer($request);
        $cart = $this->cart($request, $customer);

        return new CatalogArrayResource($this->quotes->present(
            $this->drafts->cartLines($cart),
            $customer,
            $cart->coupon_code,
            $this->districtId($request, $customer),
        ));
    }

    /**
     * Place the order.
     *
     * The shop's fake-order checks run first (see {@see OrderGuard}): a
     * blocked number or address, a repeat order inside the window, a poor
     * delivery history, or a missing `phone_code` when mobile verification is
     * on are each refused with their own code.
     *
     * Prices and the coupon are worked out again here, stock is reserved, and
     * the cart is closed. The order starts Pending whichever way it is paid
     * for; an online payment confirms it once the gateway says it went through.
     */
    public function store(CheckoutRequest $request): JsonResponse
    {
        $customer = $this->customer($request);

        // A retry is answered before the cart is looked at: the first request
        // emptied the cart, so resolving it again would fail with "no cart"
        // where the honest answer is the order that was already placed.
        $placed = $this->alreadyPlaced($request, $customer);

        if ($placed === null) {
            /** @var array<string, mixed> $data */
            $data = $request->validated();

            $draft = $this->drafts->fromCart($request, $this->cart($request, $customer), $customer, $data);

            $this->guard->check($draft, $request->filled('phone_code') ? $request->string('phone_code')->toString() : null);

            $placed = $this->orders->place($draft);
        }

        return OrderResource::make($placed->load(['items', 'history']))
            // An online order comes back with where to send the shopper to pay.
            ->additional(['payment' => $this->payments->tryStart($placed)])
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * The order this request already placed, if it is a retry carrying the
     * same `Idempotency-Key`.
     *
     * The cart it was placed from is gone by now, so the lines cannot be
     * compared - but a key reused for a different payment method is a mistake
     * on the client's side worth saying out loud rather than answering with
     * somebody's earlier order.
     *
     * A visitor's retry must carry the same mobile number as well as the key:
     * a key alone would hand anybody who learnt it that guest's order.
     *
     * @throws IdempotencyConflictException
     */
    protected function alreadyPlaced(Request $request, ?User $customer): ?Order
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        if ($key === '') {
            return null;
        }

        $query = Order::query()->where('idempotency_key', mb_substr($key, 0, 64));

        if ($customer !== null) {
            $query->forCustomer($customer);
        } else {
            $query->whereNull('user_id')->where('contact_phone', $request->string('phone')->toString());
        }

        $order = $query->first();

        if ($order !== null && $order->payment_method->value !== $request->input('payment_method')) {
            throw new IdempotencyConflictException;
        }

        return $order;
    }

    /**
     * The district the delivery charge is worked out from: the one given, or
     * the one on the chosen address.
     */
    protected function districtId(CheckoutQuoteRequest $request, ?User $customer): ?int
    {
        if ($request->filled('district_id')) {
            return $request->integer('district_id');
        }

        if ($customer !== null && $request->filled('address_id')) {
            return $customer->addresses()->whereKey($request->integer('address_id'))->value('district_id');
        }

        return null;
    }

    /**
     * @throws EmptyCartException
     */
    protected function cart(Request $request, ?User $customer): Cart
    {
        return $this->carts->find($request, $customer) ?? throw new EmptyCartException;
    }

    protected function customer(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
