<?php

namespace App\Notifications;

use App\Models\BusinessApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells staff a B2B request has come in. The files are not attached: they
 * stay on the private disk, opened through the back office.
 */
class NewBusinessApplicationAlert extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly BusinessApplication $application)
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
        $application = $this->application;
        $who = $application->business_name !== null
            ? "{$application->contact_name} ({$application->business_name})"
            : $application->contact_name;

        $mail = (new MailMessage)
            ->subject('New B2B request: '.($application->business_name ?? $application->contact_name))
            ->line("{$who} has asked for a quotation.")
            ->line("Contact: {$application->phone}".($application->email !== null ? ", {$application->email}" : '').'.');

        $picked = $application->products()->pluck('product_name')->all();

        if ($picked !== []) {
            $mail->line('Products: '.mb_strimwidth(implode(', ', $picked), 0, 300, '...'));
        }

        if ($application->interested_in !== null) {
            $mail->line('Details: '.mb_strimwidth($application->interested_in, 0, 300, '...'));
        }

        return $mail->line('Review it and its files under Business applications in the back office.');
    }
}
