<?php

namespace App\Enums;

/**
 * When an order counts as a sale on the accounting page.
 *
 * `delivered` (the default) counts it on the day it was delivered: with cash
 * on delivery many parcels come back, and an order that was never delivered
 * earned nothing. `placed` counts it on the day it was ordered - the sales
 * pipeline, as the dashboard shows it. Either way, cancelled, returned and
 * refunded orders are never sales.
 */
enum AccountingBasis: string
{
    case Delivered = 'delivered';
    case Placed = 'placed';

    /**
     * The order column the period is matched against.
     *
     * @return literal-string
     */
    public function column(): string
    {
        return match ($this) {
            self::Delivered => 'orders.delivered_at',
            self::Placed => 'orders.placed_at',
        };
    }

    /**
     * The day of that column, as SQL - the same in MySQL and SQLite.
     *
     * @return literal-string
     */
    public function dayExpression(): string
    {
        return match ($this) {
            self::Delivered => 'date(orders.delivered_at)',
            self::Placed => 'date(orders.placed_at)',
        };
    }
}
