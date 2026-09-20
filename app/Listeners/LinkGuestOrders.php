<?php

namespace App\Listeners;

use App\Enums\ContactChannel;
use App\Events\ContactVerified;
use App\Models\CouponRedemption;
use App\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Attaches orders placed as a guest to the account that has just proved it
 * owns that phone number or email address.
 *
 * Proof is the point: someone could type any number at checkout, so guest
 * orders are only handed over once a one-time code - or Google, for an email -
 * has shown the person really holds it. Only the channel just verified is
 * matched; verifying an email does not claim orders placed with some phone
 * number.
 */
class LinkGuestOrders implements ShouldQueue
{
    public function handle(ContactVerified $event): void
    {
        $user = $event->user;

        [$column, $value] = $event->channel === ContactChannel::Phone
            ? ['contact_phone', $user->phone]
            : ['contact_email', $user->email];

        if ($value === null) {
            return;
        }

        $orders = Order::query()->whereNull('user_id')->where($column, $value)->get();

        foreach ($orders as $order) {
            $order->forceFill(['user_id' => $user->id])->save();

            CouponRedemption::query()
                ->where('order_id', $order->id)
                ->whereNull('user_id')
                ->update(['user_id' => $user->id]);
        }
    }
}
