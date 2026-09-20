<?php

namespace App\Enums;

/**
 * Where an order came from: the cart, or the Buy Now button on a product
 * page, which a visitor can use without an account.
 */
enum OrderSource: string
{
    case Cart = 'cart';
    case BuyNow = 'buy_now';
}
