<?php

namespace App\Notifications\Channels;

use App\Services\Sms\SmsManager;
use Illuminate\Notifications\Notification;

/**
 * Delivers a notification as a text message through the configured SMS driver.
 *
 * A notification using it lists this class in `via()` and implements
 * `toSms($notifiable): string`. The number comes from the notifiable's `sms`
 * route: `routeNotificationForSms()` on a model, or
 * `Notification::route('sms', $number)` for someone without an account.
 */
class SmsChannel
{
    public function __construct(protected SmsManager $sms) {}

    public function send(object $notifiable, Notification $notification): void
    {
        $to = method_exists($notifiable, 'routeNotificationFor')
            ? $notifiable->routeNotificationFor('sms', $notification)
            : null;

        if (! is_string($to) || $to === '' || ! method_exists($notification, 'toSms')) {
            return;
        }

        $this->sms->driver()->send($to, (string) $notification->toSms($notifiable));
    }
}
