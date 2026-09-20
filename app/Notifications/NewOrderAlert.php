<?php

namespace App\Notifications;

use App\Models\Order;
use App\Services\Money\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the shop an order has come in, so cash orders get confirmed by phone
 * promptly.
 */
class NewOrderAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Order $order)
    {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("New order {$this->order->number} - ৳".Money::toTaka($this->order->grand_total))
            ->line("{$this->order->contact_name} ({$this->order->contact_phone}) placed order {$this->order->number}.")
            ->line('Total: ৳'.Money::toTaka($this->order->grand_total).', paying by '.$this->order->payment_method->value.'.')
            ->line($this->order->items->count().' line(s). It is waiting to be confirmed.');
    }
}
