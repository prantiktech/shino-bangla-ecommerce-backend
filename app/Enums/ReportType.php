<?php

namespace App\Enums;

/**
 * The reports the back office can produce.
 *
 * Each one is a question the shop actually asks - what sold, what it earned,
 * what is sitting on the shelf, what the taxman is owed - rather than a
 * generic query builder pointed at the database.
 */
enum ReportType: string
{
    /** Day by day: orders, what they came to, what was discounted. */
    case Sales = 'sales';

    /** Per product: units sold, what they brought in, what they cost. */
    case Product = 'product';

    /** What is on the shelf and what it is worth. */
    case Inventory = 'inventory';

    /** Per customer: how often they buy and how much they spend. */
    case Customer = 'customer';

    /** One row per order, for reconciling against anything else. */
    case Order = 'order';

    /** Which discounts were used, and what they cost. */
    case Coupon = 'coupon';

    /** VAT collected at each rate - what the return is built from. */
    case Tax = 'tax';

    /** Month by month: revenue against cost. */
    case Revenue = 'revenue';

    public function label(): string
    {
        return match ($this) {
            self::Sales => 'Sales by day',
            self::Product => 'Sales by product',
            self::Inventory => 'Stock on hand',
            self::Customer => 'Customers',
            self::Order => 'Orders',
            self::Coupon => 'Coupon use',
            self::Tax => 'VAT collected',
            self::Revenue => 'Revenue by month',
        };
    }

    /**
     * Whether this report is about a period of time. Stock is about right
     * now, so a date range would mean nothing.
     */
    public function isDated(): bool
    {
        return $this !== self::Inventory;
    }

    /**
     * Whether this report has a profit column, which only readers holding
     * `profit.view` are given.
     */
    public function showsProfit(): bool
    {
        return in_array($this, [self::Product, self::Revenue], true);
    }
}
