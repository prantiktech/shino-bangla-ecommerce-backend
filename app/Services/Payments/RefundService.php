<?php

namespace App\Services\Payments;

use App\Enums\ActivityLogName;
use App\Enums\PaymentState;
use App\Enums\PaymentStatus;
use App\Enums\RefundState;
use App\Exceptions\RefundNotPossibleException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Money\Money;
use App\Services\Orders\OrderStatusService;

/**
 * Sends money back through the gateway it came in by.
 *
 * Refunds are partial by default - a customer who returns one of three items
 * gets a third back - so what has already been refunded is counted every time
 * and an order can never give back more than it took.
 *
 * The gateway does not hand the money over at once: it accepts the request and
 * works on it. The refund is therefore recorded as processing, not completed,
 * and `payments:poll-refunds` asks how it went.
 */
class RefundService
{
    public function __construct(
        protected SslCommerzClient $gateway,
        protected AuditLogger $audit,
        protected OrderStatusService $statuses,
    ) {}

    /**
     * @throws RefundNotPossibleException
     */
    public function refund(Order $order, int $amount, string $reason, ?User $actor = null): Refund
    {
        $payment = $this->settledPayment($order);
        $remaining = $this->refundable($order, $payment);

        if ($amount <= 0 || $amount > $remaining) {
            throw new RefundNotPossibleException(
                'The most that can be refunded on this order is ৳'.Money::toTaka($remaining).'.',
            );
        }

        if ($payment->bank_tran_id === null) {
            throw new RefundNotPossibleException('This payment has no bank transaction to refund against.');
        }

        $refund = new Refund;
        $refund->forceFill([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'amount' => $amount,
            'reason' => $reason,
            'user_id' => $actor?->id,
        ])->save();

        $answer = $this->gateway->refund($payment->bank_tran_id, $amount, $reason);
        $accepted = in_array($answer['APIConnect'] ?? null, ['DONE', 'SUCCESS'], true)
            && in_array($answer['status'] ?? null, ['success', 'processing'], true);

        $refund->forceFill([
            // A request the gateway never took stays as it is: the row is the
            // record that somebody asked, and it can be sent again.
            'state' => $accepted ? RefundState::Processing : RefundState::Requested,
            'refund_ref_id' => is_string($answer['refund_ref_id'] ?? null) ? $answer['refund_ref_id'] : null,
            'gateway_status' => is_string($answer['status'] ?? null) ? $answer['status'] : null,
            'payload' => array_diff_key($answer, array_flip(['store_id', 'store_passwd'])),
        ])->save();

        if ($accepted) {
            $this->applyToOrder($order, $payment, $actor);
        }

        $this->audit->record(
            $actor === null ? ActivityLogName::System : ActivityLogName::Admin,
            'order_refund',
            "Order {$order->number}: refund of ৳".Money::toTaka($amount).($accepted ? ' sent to the gateway' : ' recorded but not sent'),
            subject: $order,
            properties: ['amount' => $amount, 'reason' => $reason, 'accepted' => $accepted],
            causer: $actor,
        );

        return $refund;
    }

    /**
     * How much of this order could still be given back.
     */
    public function refundable(Order $order, ?Payment $payment = null): int
    {
        $payment ??= $this->settledPayment($order);

        $alreadyRefunded = (int) $order->refunds()
            ->whereIn('state', [RefundState::Requested, RefundState::Processing, RefundState::Completed])
            ->sum('amount');

        return max(0, $payment->amount - $alreadyRefunded);
    }

    /**
     * Once money has gone back, the order says so: fully refunded when all of
     * it has, partially when some of it has.
     */
    protected function applyToOrder(Order $order, Payment $payment, ?User $actor): void
    {
        $remaining = $this->refundable($order->refresh(), $payment);

        $this->statuses->changePaymentStatus(
            $order,
            $remaining === 0 ? PaymentStatus::Refunded : PaymentStatus::PartiallyRefunded,
            $actor,
            'Refund sent to the gateway',
        );
    }

    /**
     * The attempt that actually took the money.
     *
     * @throws RefundNotPossibleException
     */
    protected function settledPayment(Order $order): Payment
    {
        $payment = $order->payments()
            ->where('state', PaymentState::Validated)
            ->orderByDesc('id')
            ->first();

        return $payment ?? throw new RefundNotPossibleException(
            'This order was not paid for online, so there is nothing to refund through the gateway.',
        );
    }
}
