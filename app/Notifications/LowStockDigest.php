<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The morning list of what is running out, for staff who look after stock.
 */
class LowStockDigest extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<array{sku: string, name: string, stock: int}>  $lines  the lowest first, capped
     */
    public function __construct(
        public readonly array $lines,
        public readonly int $lowCount,
        public readonly int $outCount,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject("Stock alert: {$this->outCount} out of stock, {$this->lowCount} running low")
            ->line("{$this->outCount} variant(s) are out of stock and {$this->lowCount} are running low.");

        foreach ($this->lines as $line) {
            $message->line("{$line['sku']} - {$line['name']}: {$line['stock']} left");
        }

        return $message->line('The full list is on the inventory screen, filtered by "low" or "out".');
    }
}
