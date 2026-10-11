<?php

namespace App\Services\Payments;

use App\Enums\ActivityLogName;
use App\Enums\OrderStatus;
use App\Enums\PaymentState;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\Audit\AuditLogger;
use App\Services\Money\Money;
use App\Services\Orders\OrderStatusService;
use Illuminate\Support\Facades\DB;

/**
 * Decides whether an order has really been paid for.
 *
 * Nothing the browser brings back is trusted - not the amount, not the status,
 * not even that the payment happened. The only thing taken from the redirect
 * is the `val_id`, which is then used to ask the gateway directly. The answer
 * must agree on all four counts before a single taka is treated as received:
 *
 *   - the gateway says VALID or VALIDATED;
 *   - the transaction is the one we started;
 *   - the amount equals the order's total, to the poisha;
 *   - the currency is the one the order was priced in.
 *
 * Confirming is idempotent and takes a lock, so an IPN and a redirect racing
 * each other confirm the order once between them.
 */
class PaymentConfirmationService
{
    public function __construct(
        protected SslCommerzClient $gateway,
        protected OrderStatusService $statuses,
        protected AuditLogger $audit,
    ) {}

    /**
     * Settle one attempt, by the transaction id the gateway reported.
     *
     * Returns the payment when there is one to speak of, or null when the
     * transaction is unknown - which is what a forged callback looks like.
     */
    public function confirm(string $tranId, ?string $valId): ?Payment
    {
        $payment = Payment::query()->where('tran_id', $tranId)->with('order')->first();

        if ($payment === null) {
            return null;
        }

        // Already settled: an IPN arriving after the redirect, or the shopper
        // reloading the page. Nothing to do, and certainly nothing to undo.
        if ($payment->state->isSettled()) {
            return $payment;
        }

        if ($valId === null || $valId === '') {
            return $this->fail($payment, 'The gateway sent no validation id.');
        }

        $answer = $this->gateway->validate($valId);
        $problem = $this->disagreement($payment, $answer);

        if ($problem !== null) {
            return $this->fail($payment, $problem, $answer);
        }

        return $this->settle($payment, $valId, $answer);
    }

    /**
     * Record that an attempt did not go through. The order is left alone: it
     * is still waiting, and the shopper may try again until its window closes.
     */
    public function markFailed(string $tranId, PaymentState $state, ?string $reason = null): ?Payment
    {
        $payment = Payment::query()->where('tran_id', $tranId)->first();

        if ($payment === null || $payment->state->isSettled()) {
            return $payment;
        }

        $payment->forceFill([
            'state' => $state,
            'failure_reason' => $reason ?? ($state === PaymentState::Cancelled ? 'The shopper cancelled the payment.' : null),
        ])->save();

        $this->audit->record(
            ActivityLogName::System,
            $state === PaymentState::Cancelled ? 'payment_cancelled' : 'payment_failed',
            "Payment {$payment->tran_id} ".($state === PaymentState::Cancelled ? 'was cancelled by the shopper' : 'did not go through'),
            subject: $payment,
            properties: ['reason' => $payment->failure_reason],
        );

        if ($payment->order?->payment_status === PaymentStatus::Pending) {
            $this->statuses->changePaymentStatus($payment->order, PaymentStatus::Failed, null, "Payment {$payment->tran_id} did not go through");
        }

        return $payment;
    }

    /**
     * Why the gateway's answer cannot be accepted, or null when it can.
     *
     * @param  array<string, mixed>  $answer
     */
    protected function disagreement(Payment $payment, array $answer): ?string
    {
        $status = is_string($answer['status'] ?? null) ? $answer['status'] : '';

        if (! in_array($status, ['VALID', 'VALIDATED'], true)) {
            return $status === '' ? 'The gateway could not be reached.' : "The gateway reports {$status}.";
        }

        if (($answer['tran_id'] ?? null) !== $payment->tran_id) {
            return 'The gateway answered about a different transaction.';
        }

        $received = Money::fromDecimal((string) ($answer['amount'] ?? 0));

        // Short by any amount is not paid for. Over is not celebrated either:
        // it means something is wrong with the request we sent.
        if ($received !== $payment->amount) {
            return 'The amount paid does not match the order total.';
        }

        if (($answer['currency'] ?? $payment->currency) !== $payment->currency) {
            return 'The payment was made in a different currency.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    protected function settle(Payment $payment, string $valId, array $answer): Payment
    {
        $order = $payment->order;

        DB::transaction(function () use ($payment, $valId, $answer, $order): void {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->state->isSettled()) {
                return;
            }

            // The money is real either way, so it is always recorded. What it
            // means for the order depends on whether the order still stands:
            // a cancelled order has already put its stock back, and that
            // stock may since have been sold to somebody else.
            $late = $order === null || ! in_array($order->status, [OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::OnHold], true);

            $payment->forceFill([
                'state' => $late ? PaymentState::ValidatedAfterCancel : PaymentState::Validated,
                'val_id' => $valId,
                'bank_tran_id' => $this->text($answer, 'bank_tran_id'),
                'card_type' => $this->text($answer, 'card_type'),
                'card_issuer' => $this->text($answer, 'card_issuer'),
                'amount_received' => Money::fromDecimal((string) ($answer['amount'] ?? 0)),
                'validated_at' => now(),
                'payload' => $this->redact($answer),
            ])->save();
        });

        $payment->refresh();

        if ($payment->state === PaymentState::ValidatedAfterCancel) {
            $this->audit->record(
                ActivityLogName::System,
                'payment_after_cancel',
                "Payment {$payment->tran_id} arrived for order ".($order->number ?? '?').', which is no longer open',
                subject: $payment,
                properties: ['order_status' => $order?->status->value, 'amount' => $payment->amount],
            );

            return $payment;
        }

        if ($order !== null) {
            // Paying is the whole of the shop's check for an online order, so
            // this both records the money and confirms the order.
            $this->statuses->markPaid($order, null, "Paid online ({$payment->tran_id})");
        }

        $this->audit->record(
            ActivityLogName::System,
            'payment_validated',
            'Order '.($order->number ?? '?').' paid online',
            subject: $payment,
            properties: ['amount' => $payment->amount, 'card_type' => $payment->card_type],
        );

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    protected function fail(Payment $payment, string $reason, array $answer = []): Payment
    {
        $payment->forceFill([
            'state' => PaymentState::Failed,
            'failure_reason' => mb_substr($reason, 0, 255),
            'payload' => $answer === [] ? $payment->payload : $this->redact($answer),
        ])->save();

        if ($payment->order?->payment_status === PaymentStatus::Pending) {
            $this->statuses->changePaymentStatus($payment->order, PaymentStatus::Failed, null, "Payment {$payment->tran_id} did not go through");
        }

        $this->audit->record(
            ActivityLogName::Security,
            'payment_rejected',
            "Payment {$payment->tran_id} was not accepted: {$reason}",
            subject: $payment,
            properties: ['reason' => $reason],
        );

        return $payment;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    protected function text(array $answer, string $key): ?string
    {
        $value = $answer[$key] ?? null;

        return is_string($value) && $value !== '' ? mb_substr($value, 0, 64) : null;
    }

    /**
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    protected function redact(array $answer): array
    {
        return array_diff_key($answer, array_flip(['store_id', 'store_passwd', 'sessionkey', 'card_no']));
    }
}
