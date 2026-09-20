<?php

namespace App\Enums;

/**
 * How an order is paid for.
 */
enum PaymentMethod: string
{
    case CashOnDelivery = 'cod';
    case BankTransfer = 'bank_transfer';
    case SslCommerz = 'sslcommerz';

    /**
     * Whether the customer pays through a gateway before the shop acts on the
     * order. Cash and bank transfer are settled outside the website, so those
     * orders wait for staff.
     */
    public function isOnline(): bool
    {
        return $this === self::SslCommerz;
    }

    /**
     * How the method is named on an invoice.
     */
    public function label(): string
    {
        return match ($this) {
            self::CashOnDelivery => 'Cash on delivery',
            self::BankTransfer => 'Bank transfer',
            self::SslCommerz => 'Online payment',
        };
    }

    /**
     * The setting that switches this method on.
     */
    public function settingKey(): ?SettingKey
    {
        return match ($this) {
            self::CashOnDelivery => SettingKey::CashOnDeliveryEnabled,
            self::BankTransfer => SettingKey::BankTransferEnabled,
            self::SslCommerz => null,
        };
    }
}
