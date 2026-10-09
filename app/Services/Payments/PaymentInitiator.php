<?php

namespace App\Services\Payments;

use App\Enums\ActivityLogName;
use App\Enums\OrderStatus;
use App\Enums\PaymentState;
use App\Enums\PaymentStatus;
use App\Exceptions\ApiException;
use App\Exceptions\PaymentNotPayableException;
use App\Exceptions\PaymentSessionFailedException;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Opens a payment session and hands back the page to send the shopper to.
 *
 * Every attempt is its own row: a card refused at eight o'clock and paid at
 * ten are two rows, both with their own `tran_id`, so the shop can see what
 * happened rather than one row that keeps changing its mind.
 *
 * Nothing about the order changes here. Only the gateway's own validation API
 * may say an order has been paid for.
 */
class PaymentInitiator
{
    public function __construct(
        protected SslCommerzClient $gateway,
        protected PaymentUrls $urls,
        protected AuditLogger $audit,
    ) {}

    /**
     * @throws PaymentNotPayableException|PaymentSessionFailedException
     */
    public function start(Order $order, ?string $ipHash = null): Payment
    {
        $this->assertPayable($order);

        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => 'sslcommerz',
            'tran_id' => $this->tranId($order),
            'amount' => $order->grand_total,
            'currency' => $order->currency,
            'ip_hash' => $ipHash,
        ]);

        $answer = $this->gateway->createSession($order, $payment->tran_id, $this->urls->forGateway());
        $url = $answer['GatewayPageURL'] ?? null;

        if (($answer['status'] ?? null) !== 'SUCCESS' || ! is_string($url) || $url === '') {
            $payment->forceFill([
                'state' => PaymentState::Failed,
                'failure_reason' => $this->reason($answer),
                'payload' => $this->redact($answer),
            ])->save();

            $this->audit->record(
                ActivityLogName::System,
                'payment_failed',
                "Payment {$payment->tran_id} for order {$order->number} could not be started",
                subject: $payment,
                properties: ['reason' => $payment->failure_reason],
            );

            throw new PaymentSessionFailedException;
        }

        $payment->forceFill([
            'state' => PaymentState::Initiated,
            'gateway_url' => $url,
            'session_key' => is_string($answer['sessionkey'] ?? null) ? $answer['sessionkey'] : null,
            'initiated_at' => now(),
            'payload' => $this->redact($answer),
        ])->save();

        $this->audit->record(
            ActivityLogName::System,
            'payment_started',
            "Payment {$payment->tran_id} started for order {$order->number}",
            subject: $payment,
            properties: ['amount' => $payment->amount],
        );

        return $payment;
    }

    /**
     * Open a session for an order just placed, without letting a gateway
     * outage undo it.
     *
     * The order is already real - stock is held, the customer has been told -
     * so a gateway that will not answer must not turn a placed order into an
     * error. The response comes back with no payment block, and the shopper
     * is sent to `POST /orders/{number}/pay` to try again.
     *
     * @return array<string, mixed>|null the payment block for the response
     */
    public function tryStart(Order $order, ?string $ipHash = null): ?array
    {
        if (! $order->payment_method->isOnline()) {
            return null;
        }

        try {
            $payment = $this->start($order, $ipHash);
        } catch (ApiException $exception) {
            Log::warning('Could not open a payment session', [
                'order' => $order->number,
                'reason' => $exception->getMessage(),
            ]);

            return null;
        }

        return [
            'tran_id' => $payment->tran_id,
            'gateway_url' => $payment->gateway_url,
            'amount' => $payment->amount,
            'expires_at' => $order->payment_expires_at,
        ];
    }

    /**
     * An order can be paid for while it is waiting and unpaid, and its window
     * has not closed. Paying twice for the same order is not a thing the
     * shopper should be able to start.
     *
     * @throws PaymentNotPayableException
     */
    protected function assertPayable(Order $order): void
    {
        $open = $order->status === OrderStatus::Pending
            && $order->payment_method->isOnline()
            && in_array($order->payment_status, [PaymentStatus::Pending, PaymentStatus::Failed, PaymentStatus::Unpaid], true)
            && ($order->payment_expires_at === null || $order->payment_expires_at->isFuture());

        if (! $open) {
            throw new PaymentNotPayableException;
        }
    }

    /**
     * What the gateway will know this attempt by. The order number is in it so
     * a person reading the gateway's own reports can tell what it was for, and
     * the random tail keeps attempts on one order apart.
     */
    protected function tranId(Order $order): string
    {
        return $order->number.'-'.Str::upper(Str::random(6));
    }

    /**
     * The gateway's answer, minus the credentials it echoes back: these rows
     * are read by staff and shipped in logs.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    protected function redact(array $answer): array
    {
        return array_diff_key($answer, array_flip(['store_id', 'store_passwd', 'sessionkey']));
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    protected function reason(array $answer): string
    {
        $reason = $answer['failedreason'] ?? $answer['status'] ?? null;

        return is_string($reason) && $reason !== ''
            ? mb_substr($reason, 0, 255)
            : 'The payment gateway could not be reached.';
    }
}
