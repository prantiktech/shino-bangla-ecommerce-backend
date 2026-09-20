<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Enums\CartStatus;
use App\Exceptions\CartTokenInvalidException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\AddCartItemRequest;
use App\Http\Requests\Api\V1\Shop\ApplyCouponRequest;
use App\Http\Requests\Api\V1\Shop\UpdateCartItemRequest;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\User;
use App\Services\Cart\CartPresenter;
use App\Services\Cart\CartResolver;
use App\Services\Cart\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shopping cart, for visitors and signed-in customers alike.
 *
 * A visitor's first `POST /cart/items` answers with a `token`; send it back on
 * every later cart request as `X-Cart-Token`. Signing in and calling
 * `POST /cart/claim` folds that cart into the customer's own.
 *
 * Pass `location_id` (a district) to see the delivery charge in the totals.
 * Money is in poisha; prices exclude VAT, which is in `totals.vat`.
 */
class CartController extends Controller
{
    public function __construct(
        protected CartResolver $carts,
        protected CartService $service,
        protected CartPresenter $presenter,
    ) {}

    /**
     * The cart as it stands. An empty one when there is nothing yet.
     */
    public function show(Request $request): CatalogArrayResource
    {
        $customer = $this->customer($request);
        $cart = $this->carts->find($request, $customer);

        return new CatalogArrayResource($cart === null
            ? $this->empty()
            : $this->presenter->present($cart, $customer, $this->locationId($request)));
    }

    /**
     * Add something to the cart, creating one if needed. Adding the same item
     * again increases its quantity.
     */
    public function store(AddCartItemRequest $request): JsonResponse
    {
        $customer = $this->customer($request);
        [$cart, $token] = $this->carts->findOrCreate($request, $customer);

        $this->service->add($cart, $request->integer('variant_id'), $request->integer('quantity', 1));

        return response()->json(
            ['data' => $this->presenter->present($cart, $customer, $this->locationId($request), $token)],
            // 201 whenever this call started the cart, whether or not a token
            // went with it - a signed-in customer needs none.
            $cart->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK,
        );
    }

    /**
     * Change a line's quantity.
     */
    public function update(UpdateCartItemRequest $request, int $item): CatalogArrayResource
    {
        $customer = $this->customer($request);
        $cart = $this->cart($request, $customer);

        $this->service->setQuantity($this->item($cart, $item), $request->integer('quantity'));

        return new CatalogArrayResource($this->presenter->present($cart, $customer, $this->locationId($request)));
    }

    /**
     * Remove a line.
     */
    public function destroy(Request $request, int $item): CatalogArrayResource
    {
        $customer = $this->customer($request);
        $cart = $this->cart($request, $customer);

        $this->service->remove($this->item($cart, $item));

        return new CatalogArrayResource($this->presenter->present($cart, $customer, $this->locationId($request)));
    }

    /**
     * Move a line to "saved for later". It stays in the cart's
     * `saved_for_later` list and is not part of the total.
     */
    public function saveForLater(Request $request, int $item): CatalogArrayResource
    {
        return $this->setSaved($request, $item, true);
    }

    /**
     * Move a saved line back into the cart.
     */
    public function moveToCart(Request $request, int $item): CatalogArrayResource
    {
        return $this->setSaved($request, $item, false);
    }

    protected function setSaved(Request $request, int $item, bool $saved): CatalogArrayResource
    {
        $customer = $this->customer($request);
        $cart = $this->cart($request, $customer);

        $this->service->setSavedForLater($this->item($cart, $item), $saved);

        return new CatalogArrayResource($this->presenter->present($cart, $customer, $this->locationId($request)));
    }

    /**
     * Apply a coupon. It is checked again when the order is placed.
     */
    public function applyCoupon(ApplyCouponRequest $request): CatalogArrayResource
    {
        $customer = $this->customer($request);
        $cart = $this->cart($request, $customer);
        $current = $this->presenter->present($cart, $customer, $this->locationId($request));

        $this->service->setCoupon($cart, $request->string('code')->toString(), (int) $current['totals']['subtotal']);

        return new CatalogArrayResource($this->presenter->present($cart, $customer, $this->locationId($request)));
    }

    /**
     * Take the coupon off.
     */
    public function removeCoupon(Request $request): CatalogArrayResource
    {
        $customer = $this->customer($request);
        $cart = $this->cart($request, $customer);

        $this->service->setCoupon($cart, null, 0);

        return new CatalogArrayResource($this->presenter->present($cart, $customer, $this->locationId($request)));
    }

    /**
     * Fold the cart a visitor built into the signed-in customer's own cart.
     * Requires a token; doing it twice is harmless.
     */
    public function claim(Request $request): CatalogArrayResource
    {
        $customer = $this->authenticatedUser($request);

        // Only a cart that is still open is merged: a token replayed after
        // the merge - a retried request, a stale tab - must not add the same
        // items a second time.
        $guestCart = Cart::query()
            ->where('token_hash', $this->carts->hash(trim((string) $request->header(CartResolver::HEADER, ''))))
            ->where('status', CartStatus::Active)
            ->whereNull('user_id')
            ->first();

        [$target] = $this->carts->findOrCreate($request, $customer);

        if ($guestCart !== null && ! $guestCart->is($target)) {
            $this->service->merge($guestCart, $customer, $target);
        }

        return new CatalogArrayResource($this->presenter->present($target->refresh(), $customer, $this->locationId($request)));
    }

    /**
     * @throws CartTokenInvalidException
     */
    protected function cart(Request $request, ?User $customer): Cart
    {
        return $this->carts->find($request, $customer) ?? throw new CartTokenInvalidException;
    }

    protected function item(Cart $cart, int $itemId): CartItem
    {
        return $cart->items()->whereKey($itemId)->first() ?? throw new NotFoundHttpException('That item is not in this cart.');
    }

    protected function customer(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    protected function locationId(Request $request): ?int
    {
        return $request->filled('location_id') ? $request->integer('location_id') : null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function empty(): array
    {
        return [
            'id' => null,
            'token' => null,
            'items' => [],
            'saved_for_later' => [],
            'coupon' => null,
            'coupon_error' => null,
            'totals' => ['subtotal' => 0, 'discount' => 0, 'vat' => 0, 'shipping' => 0, 'grand_total' => 0],
            'shipping' => null,
            'weight_grams' => 0,
            'item_count' => 0,
        ];
    }
}
