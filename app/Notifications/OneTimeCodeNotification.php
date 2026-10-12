<?php

namespace App\Notifications;

use App\Enums\ContactChannel;
use App\Enums\OtpPurpose;
use App\Notifications\Channels\SmsChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A one-time code, by email or text message.
 *
 * Queued, so the request that triggered it answers immediately rather than
 * waiting on a mail server or SMS gateway - which also keeps response times
 * the same whether or not an account exists. Sent only after the database
 * transaction that stored the code commits.
 */
class OneTimeCodeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly OtpPurpose $purpose,
        public readonly ContactChannel $channel,
        public readonly int $expiresInMinutes,
    ) {
        $this->afterCommit();
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel === ContactChannel::Email ? 'mail' : SmsChannel::class];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->subject())
            ->line("Your code is: {$this->code}")
            ->line("It expires in {$this->expiresInMinutes} minutes.")
            ->line('If you did not ask for this, you can ignore this email. Never share this code with anyone.');
    }

    /**
     * Short enough for a single SMS segment, with the code first so it shows
     * in the notification preview.
     */
    public function toSms(object $notifiable): string
    {
        $store = (string) config('app.name');

        return "{$this->code} is your {$store} code. Valid {$this->expiresInMinutes} min. Do not share it.";
    }

    protected function subject(): string
    {
        return match ($this->purpose) {
            OtpPurpose::Verify => 'Verify your account',
            OtpPurpose::PasswordReset => 'Reset your password',
            OtpPurpose::ContactChange => 'Confirm your new email address',
            OtpPurpose::OrderVerification => 'Confirm your order',
        };
    }
}
