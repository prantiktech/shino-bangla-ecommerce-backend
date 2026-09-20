<?php

namespace App\Notifications\Concerns;

use App\Models\User;
use App\Notifications\Channels\SmsChannel;
use Illuminate\Notifications\AnonymousNotifiable;

/**
 * Picks the channels an order message can actually go out on.
 *
 * The recipient is either the customer's account or, for a guest order, the
 * contact details on the order itself - one of which may be missing, since
 * Buy Now asks only for a mobile number. Sending on a channel with no address
 * would throw, so each one is offered only when there is somewhere to send it.
 */
trait ReachesTheCustomer
{
    /**
     * @return list<string>
     */
    protected function channelsFor(object $notifiable): array
    {
        if (! $notifiable instanceof User && ! $notifiable instanceof AnonymousNotifiable) {
            return [];
        }

        $channels = [];

        if ($notifiable->routeNotificationFor('mail', $this) !== null) {
            $channels[] = 'mail';
        }

        if ($notifiable->routeNotificationFor('sms', $this) !== null) {
            $channels[] = SmsChannel::class;
        }

        return $channels;
    }
}
