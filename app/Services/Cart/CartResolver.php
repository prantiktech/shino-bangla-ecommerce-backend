<?php

namespace App\Services\Cart;

use App\Enums\CartStatus;
use App\Exceptions\CartTokenInvalidException;
use App\Models\Cart;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Finds the cart a request belongs to.
 *
 * A signed-in customer has one cart, found by their account. A visitor who
 * has not signed in gets a token the first time they add something; the
 * frontend sends it back as `X-Cart-Token`. Only the token's hash is stored,
 * so the database never holds anything that could be used to open somebody
 * else's cart.
 */
class CartResolver
{
    public const string HEADER = 'X-Cart-Token';

    /**
     * The existing cart for this request, or null. A token that matches no
     * usable cart is an error rather than silently a new cart: the frontend
     * needs to know to forget it.
     *
     * @throws CartTokenInvalidException
     */
    public function find(Request $request, ?User $customer): ?Cart
    {
        if ($customer !== null) {
            return $this->forUser($customer);
        }

        $token = $this->token($request);

        if ($token === null) {
            return null;
        }

        $cart = Cart::query()
            ->where('token_hash', $this->hash($token))
            ->where('status', CartStatus::Active)
            ->first();

        return $cart ?? throw new CartTokenInvalidException;
    }

    /**
     * The cart for this request, creating one if there is none.
     *
     * @return array{0: Cart,1: string|null} the cart, and the token to hand
     *                                       back when one was just issued
     */
    public function findOrCreate(Request $request, ?User $customer): array
    {
        $cart = $this->find($request, $customer);

        if ($cart !== null) {
            return [$cart, null];
        }

        if ($customer !== null) {
            return [$this->createForUser($customer), null];
        }

        $token = Str::random(40);

        $cart = new Cart;
        $cart->forceFill([
            'token_hash' => $this->hash($token),
            'status' => CartStatus::Active,
            'last_activity_at' => now(),
        ])->save();

        return [$cart, $token];
    }

    public function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    protected function token(Request $request): ?string
    {
        $token = trim((string) $request->header(self::HEADER, ''));

        return $token === '' ? null : $token;
    }

    protected function forUser(User $customer): ?Cart
    {
        return Cart::query()
            ->where('user_id', $customer->id)
            ->where('status', CartStatus::Active)
            ->latest('id')
            ->first();
    }

    protected function createForUser(User $customer): Cart
    {
        $cart = $this->forUser($customer);

        if ($cart !== null) {
            return $cart;
        }

        $cart = new Cart;
        $cart->forceFill(['user_id' => $customer->id, 'status' => CartStatus::Active, 'last_activity_at' => now()])->save();

        return $cart;
    }
}
