<?php

namespace App\Enums;

/**
 * What the accounting breakdown splits sales, cost and profit by.
 */
enum AccountingDimension: string
{
    case Product = 'product';
    case Category = 'category';
    case PaymentMethod = 'payment_method';
    case Source = 'source';
    case District = 'district';
    case ExpenseCategory = 'expense_category';

    /**
     * Whether the figures come from order lines (goods only, no delivery
     * charge) rather than whole orders.
     */
    public function isPerLine(): bool
    {
        return in_array($this, [self::Product, self::Category], true);
    }
}
