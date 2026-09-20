<?php

namespace App\Notifications;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Notifications\Concerns\ReachesTheCustomer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the customer their order has moved on: confirmed, shipped, delivered
 * or cancelled. The in-between steps the shop uses to organise itself
 * (processing, packed) are not worth an email.
 */
class OrderStatusNotification extends Notification implements ShouldQueue
{
    use Queueable, ReachesTheCustomer;

    /**
     * @var list<string>
     */
    public const array NOTIFIABLE = ['confirmed', 'shipped', 'delivered', 'cancelled', 'refunded'];

    public function __construct(public readonly Order $order, public readonly OrderStatus $status)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $this->channelsFor($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Order {$this->order->number}: {$this->headline()}")
            ->greeting("Hello {$this->order->contact_name},")
            ->line($this->body());
    }

    public function toSms(object $notifiable): string
    {
        return "Order {$this->order->number}: {$this->headline()}.";
    }

    protected function headline(): string
    {
        return match ($this->status) {
            OrderStatus::Confirmed => 'confirmed',
            OrderStatus::Shipped => 'on its way',
            OrderStatus::Delivered => 'delivered',
            OrderStatus::Cancelled => 'cancelled',
            OrderStatus::Refunded => 'refunded',
            default => $this->status->value,
        };
    }

    protected function body(): string
    {
        $days = $this->order->delivery_days_max;

        return match ($this->status) {
            OrderStatus::Confirmed => 'Your order is confirmed and we are getting it ready'
                .($days === null ? '.' : ", and expect to deliver within {$days} days."),
            OrderStatus::Shipped => 'Your order is on its way.',
            OrderStatus::Delivered => 'Your order has been delivered. We hope all is well with it - you can review what you bought from your account.',
            OrderStatus::Cancelled => 'Your order has been cancelled. If you did not ask for this, please contact us.',
            OrderStatus::Refunded => 'Your refund has been sent.',
            default => "Your order is now {$this->status->value}.",
        };
    }
}
