<?php

namespace App\Notifications;

use App\Models\NewsletterCampaign;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One newsletter, to one address.
 *
 * Every copy carries that reader's own unsubscribe link: a mailing without one
 * is what gets a shop's domain blocked.
 */
class NewsletterMessage extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly NewsletterCampaign $campaign,
        public readonly string $token,
    ) {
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
        $unsubscribe = config('app.frontend_url').'/newsletter/unsubscribe?token='.$this->token;

        return (new MailMessage)
            ->subject($this->campaign->subject)
            ->line($this->campaign->body)
            ->line('---')
            ->line("If you would rather not hear from us, unsubscribe here: {$unsubscribe}");
    }
}
