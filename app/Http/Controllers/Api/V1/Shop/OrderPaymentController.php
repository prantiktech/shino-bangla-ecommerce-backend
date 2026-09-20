<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\PayOrderRequest;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Payments\PaymentInitiator;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Starting - or restarting - an online payment.
 *
 * The answer carries `gateway_url`; send the shopper there. A payment that
 * failed or was abandoned can be started again while the order's window is
 * still open, and each attempt is recorded separately.
 *
 * A guest proves the order is theirs with the mobile number it was placed
 * with, the same way tracking does.
 */
class OrderPaymentController extends Controller
{
    public function __construct(protected PaymentInitiator $payments) {}

    public function store(PayOrderRequest $request, string $number): CatalogArrayResource
    {
        $payment = $this->payments->start($this->order($request, $number), $this->ipHash($request));

        return new CatalogArrayResource([
            'order_number' => $number,
            'tran_id' => $payment->tran_id,
            'gateway_url' => $payment->gateway_url,
            'amount' => $payment->amount,
            'expires_at' => $payment->order?->payment_expires_at,
        ]);
    }

    /**
     * The order, if this caller can show it is theirs.
     */
    protected function order(PayOrderRequest $request, string $number): Order
    {
        $query = Order::query()->where('number', $number);
        $customer = $request->user();

        if ($customer instanceof User) {
            $query->forCustomer($customer);
        } else {
            $phone = app(IdentifierNormalizer::class)->normalize($request->string('phone')->toString());

            if ($phone === null || $phone->isEmail()) {
                throw new NotFoundHttpException;
            }

            $query->where('contact_phone', $phone->value);
        }

        return $query->first() ?? throw new NotFoundHttpException;
    }

    /**
     * The address is hashed, not stored - enough to tie attempts together
     * without keeping anyone's IP address.
     */
    protected function ipHash(Request $request): ?string
    {
        $ip = $request->ip();

        return $ip === null ? null : hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
