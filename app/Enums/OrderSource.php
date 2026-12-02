<?php

namespace App\Enums;

/**
 * Where an order came from: the cart, the Buy Now button on a product page
 * (which a visitor can use without an account), or staff in the admin panel.
 */
enum OrderSource: string
{
    case Cart = 'cart';
    case BuyNow = 'buy_now';

    /**
     * Placed by staff from the admin panel, for an order taken by phone,
     * Facebook or WhatsApp; `orders.placed_by` says who.
     */
    case Staff = 'staff';

    public function label(): string
    {
        return match ($this) {
            self::Cart => 'Cart',
            self::BuyNow => 'Buy Now',
            self::Staff => 'Staff',
        };
    }
}
