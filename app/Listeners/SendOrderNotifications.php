<?php

namespace App\Listeners;

use App\Enums\OrderStatus;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Models\User;
use App\Notifications\NewOrderAlert;
use App\Notifications\OrderPlacedNotification;
use App\Notifications\OrderStatusNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/**
 * Tells the customer, and the shop, what has happened to an order.
 *
 * A guest has no account to notify, so messages go to the phone number and
 * email address on the order itself.
 */
class SendOrderNotifications
{
    public function placed(OrderPlaced $event): void
    {
        $order = $event->order->loadMissing('items');

        Notification::send($this->customer($order), new OrderPlacedNotification($order));
        Notification::send($this->staff(), new NewOrderAlert($order));
    }

    public function statusChanged(OrderStatusChanged $event): void
    {
        if (! in_array($event->to->value, OrderStatusNotification::NOTIFIABLE, true)) {
            return;
        }

        // Coming off hold puts the order back where the customer already knew
        // it was; telling them it is confirmed a second time would only confuse.
        if ($event->from === OrderStatus::OnHold && $event->to !== OrderStatus::Cancelled) {
            return;
        }

        Notification::send($this->customer($event->order), new OrderStatusNotification($event->order, $event->to));
    }

    /**
     * Where to reach the buyer: their account if they have one, otherwise the
     * details they gave with the order.
     */
    protected function customer(Order $order): User|AnonymousNotifiable
    {
        $customer = $order->customer;

        if ($customer instanceof User) {
            return $customer;
        }

        $notifiable = new AnonymousNotifiable;
        $notifiable->route('sms', $order->contact_phone);

        if ($order->contact_email !== null) {
            $notifiable->route('mail', $order->contact_email);
        }

        return $notifiable;
    }

    /**
     * Staff who look after orders, and the owner.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    protected function staff(): \Illuminate\Support\Collection
    {
        return User::permission(PermissionName::OrdersView->value)->get()
            ->merge(User::role(RoleName::SuperAdmin->value)->get())
            ->unique('id')
            ->filter(static fn (User $user): bool => $user->is_active && $user->email !== null && $user->email_verified_at !== null)
            ->values();
    }
}
