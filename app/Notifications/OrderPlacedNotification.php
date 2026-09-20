<?php

namespace App\Notifications;

use App\Models\Order;
use App\Notifications\Concerns\ReachesTheCustomer;
use App\Services\Money\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * "We have your order." Sent to the customer by email where there is one, and
 * by SMS to the number on the order - a guest who bought with Buy Now may
 * have given nothing else.
 */
class OrderPlacedNotification extends Notification implements ShouldQueue
{
    use Queueable, ReachesTheCustomer;

    public function __construct(public readonly Order $order)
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
        $message = (new MailMessage)
            ->subject("Order {$this->order->number} received")
            ->greeting("Thank you, {$this->order->contact_name}.")
            ->line("We have your order {$this->order->number}.");

        foreach ($this->order->items as $item) {
            $label = $item->variant_label === null ? $item->product_name : "{$item->product_name} ({$item->variant_label})";
            $message->line("{$item->quantity} x {$label} - ৳".Money::toTaka($item->line_total));
        }

        return $message
            ->line('Total: ৳'.Money::toTaka($this->order->grand_total).' ('.$this->paymentLine().')')
            ->line('We will be in touch as it progresses. You can follow it with your order number and phone number.');
    }

    public function toSms(object $notifiable): string
    {
        return "Order {$this->order->number} received. Total Tk ".Money::toTaka($this->order->grand_total)
            .'. We will call to confirm.';
    }

    protected function paymentLine(): string
    {
        return match ($this->order->payment_method->value) {
            'cod' => 'cash on delivery',
            'bank_transfer' => 'bank transfer',
            default => 'paid online',
        };
    }
}
