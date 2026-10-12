<?php

namespace App\Notifications;

use App\Models\BusinessApplication;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells staff a business has applied. The documents are not attached: an
 * identity card has no business sitting in a mailbox.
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

        return (new MailMessage)
            ->subject("New business application: {$application->business_name}")
            ->line("{$application->business_name} ({$application->business_type->label()}) has applied to buy wholesale.")
            ->line("Contact: {$application->contact_name}, {$application->phone}".($application->email !== null ? ", {$application->email}" : '').'.')
            ->line('Review it and its documents under Business applications in the back office.');
    }
}
