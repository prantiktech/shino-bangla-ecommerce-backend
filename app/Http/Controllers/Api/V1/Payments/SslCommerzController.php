<?php

namespace App\Http\Controllers\Api\V1\Payments;

use App\Enums\PaymentState;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Payments\PaymentConfirmationService;
use App\Services\Payments\PaymentUrls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where SSLCommerz sends the shopper, and the shop's server, when a payment
 * ends.
 *
 * These are the only endpoints in the API that do not answer in JSON: three of
 * them are landed on by a browser being posted back from the gateway, and they
 * redirect the shopper into the frontend. Nothing in that POST is trusted -
 * only the `tran_id` and `val_id` are taken from it, and the gateway is then
 * asked directly what happened.
 *
 * `ipn` is the gateway's own server calling this one. It is the callback that
 * matters: a shopper who closes the tab after paying never reaches `success`,
 * and their order would otherwise sit unpaid until it expired.
 */
class SslCommerzController extends Controller
{
    public function __construct(
        protected PaymentConfirmationService $payments,
        protected PaymentUrls $urls,
    ) {}

    /**
     * The shopper says the payment worked. That is checked with the gateway
     * before anything is believed.
     */
    public function success(Request $request): RedirectResponse
    {
        $payment = $this->payments->confirm($this->tranId($request), $this->valId($request));

        $status = match (true) {
            $payment === null => 'unknown',
            $payment->state === PaymentState::Validated => 'paid',
            $payment->state === PaymentState::ValidatedAfterCancel => 'late',
            default => 'failed',
        };

        return $this->toFrontend($payment?->order, $status);
    }

    /**
     * The gateway turned the payment down.
     */
    public function fail(Request $request): RedirectResponse
    {
        $payment = $this->payments->markFailed(
            $this->tranId($request),
            PaymentState::Failed,
            $this->reason($request),
        );

        return $this->toFrontend($payment?->order, 'failed');
    }

    /**
     * The shopper changed their mind on the payment page.
     */
    public function cancel(Request $request): RedirectResponse
    {
        $payment = $this->payments->markFailed($this->tranId($request), PaymentState::Cancelled);

        return $this->toFrontend($payment?->order, 'cancelled');
    }

    /**
     * The gateway's server telling this one what happened, whether or not the
     * shopper ever came back. Answers `200` regardless, so the gateway stops
     * retrying; what it says is settled by asking the gateway, not by this
     * request's body.
     */
    public function ipn(Request $request): JsonResponse
    {
        $this->payments->confirm($this->tranId($request), $this->valId($request));

        return response()->json(['received' => true], Response::HTTP_OK);
    }

    protected function toFrontend(?Order $order, string $status): RedirectResponse
    {
        return redirect()->away($this->urls->frontend($order, $status), Response::HTTP_SEE_OTHER);
    }

    protected function tranId(Request $request): string
    {
        return mb_substr(trim((string) $request->input('tran_id', '')), 0, 64);
    }

    protected function valId(Request $request): ?string
    {
        $valId = trim((string) $request->input('val_id', ''));

        return $valId === '' ? null : mb_substr($valId, 0, 64);
    }

    protected function reason(Request $request): ?string
    {
        $reason = $request->input('error') ?? $request->input('failedreason');

        return is_string($reason) && $reason !== '' ? mb_substr($reason, 0, 255) : null;
    }
}
