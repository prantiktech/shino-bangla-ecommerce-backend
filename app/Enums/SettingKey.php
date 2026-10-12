<?php

namespace App\Enums;

use App\Rules\RequiresSmsProvider;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Every store-wide setting the owner can change, with its type, default and
 * validation rules.
 *
 * The `settings` table stores only values that differ from these defaults, so
 * adding a setting is a new case here and nothing else. Money is in poisha and
 * rates in basis points (1500 = 15%), like everywhere else in the API.
 *
 * Secrets never belong here: gateway credentials stay in the environment.
 */
enum SettingKey: string
{
    case StoreName = 'store_name';
    case StoreEmail = 'store_email';
    case StorePhone = 'store_phone';
    case StoreAddress = 'store_address';

    /** Fallback VAT rate for categories that set none of their own. */
    case DefaultVatRate = 'default_vat_rate_bp';

    /** Whether the delivery charge carries VAT as well as the goods. */
    case VatOnShipping = 'vat_on_shipping';

    /** Stock at or below this counts as low, unless a variant sets its own. */
    case LowStockThreshold = 'low_stock_threshold';

    case CashOnDeliveryEnabled = 'cod_enabled';
    case BankTransferEnabled = 'bank_transfer_enabled';

    /** Account details shown to a shopper who chooses bank transfer. */
    case BankTransferInstructions = 'bank_transfer_instructions';

    /** How long an online payment may stay unpaid before the order is cancelled. */
    case OrderPaymentTimeout = 'order_payment_timeout_minutes';

    /** The shopper proves the order's mobile number with a code before ordering. */
    case OrderPhoneVerification = 'order_phone_verification';

    /** Send the "order received" message by SMS as well as by email. */
    case OrderConfirmationSms = 'order_confirmation_sms';

    /** Refuse a second order from the same mobile number within the window. */
    case DuplicateOrderBlock = 'duplicate_order_block';
    case DuplicateOrderMinutes = 'duplicate_order_minutes';

    /**
     * Refuse orders from a mobile number whose delivered share of finished
     * parcels at this shop is below the ratio - once it has enough of them to
     * judge.
     */
    case CourierProtection = 'courier_protection';
    case CourierMinSuccessRate = 'courier_min_success_rate';
    case CourierMinParcels = 'courier_min_parcels';

    case LogoUrl = 'logo_url';
    case FaviconUrl = 'favicon_url';
    case InvoiceLogoUrl = 'invoice_logo_url';

    /**
     * The PHP type a value is stored and returned as. A trailing `?` means the
     * setting may be empty.
     */
    public function type(): string
    {
        return match ($this) {
            self::StoreName => 'string',
            self::StoreEmail,
            self::StorePhone,
            self::StoreAddress,
            self::BankTransferInstructions,
            self::LogoUrl,
            self::FaviconUrl,
            self::InvoiceLogoUrl => '?string',
            self::DefaultVatRate,
            self::LowStockThreshold,
            self::OrderPaymentTimeout,
            self::DuplicateOrderMinutes,
            self::CourierMinSuccessRate,
            self::CourierMinParcels => 'int',
            self::VatOnShipping,
            self::CashOnDeliveryEnabled,
            self::BankTransferEnabled,
            self::OrderPhoneVerification,
            self::OrderConfirmationSms,
            self::DuplicateOrderBlock,
            self::CourierProtection => 'bool',
        };
    }

    /**
     * The value used until the owner sets one.
     *
     * VAT defaults to zero on purpose: the rate is the owner's to declare, and
     * charging tax nobody configured would be worse than charging none.
     */
    public function default(): string|int|bool|null
    {
        return match ($this) {
            self::StoreName => (string) config('app.name'),
            self::DefaultVatRate => 0,
            self::VatOnShipping => false,
            self::LowStockThreshold => 5,
            self::CashOnDeliveryEnabled => true,
            self::BankTransferEnabled => false,
            self::OrderPaymentTimeout => 30,
            self::OrderPhoneVerification,
            self::OrderConfirmationSms,
            self::DuplicateOrderBlock,
            self::CourierProtection => false,
            self::DuplicateOrderMinutes => 15,
            self::CourierMinSuccessRate => 50,
            self::CourierMinParcels => 3,
            default => null,
        };
    }

    /**
     * Validation for a value submitted through the settings endpoint.
     *
     * @return list<ValidationRule|string>
     */
    public function rules(): array
    {
        return match ($this) {
            self::StoreName => ['required', 'string', 'max:120'],
            self::StoreEmail => ['nullable', 'string', 'email:rfc', 'max:255'],
            self::StorePhone => ['nullable', 'string', 'max:32'],
            self::StoreAddress => ['nullable', 'string', 'max:500'],
            self::BankTransferInstructions => ['nullable', 'string', 'max:2000'],
            self::DefaultVatRate => ['required', 'integer', 'min:0', 'max:10000'],
            self::LowStockThreshold => ['required', 'integer', 'min:0', 'max:100000'],
            self::OrderPaymentTimeout => ['required', 'integer', 'min:5', 'max:1440'],
            self::VatOnShipping,
            self::CashOnDeliveryEnabled,
            self::BankTransferEnabled,
            self::DuplicateOrderBlock,
            self::CourierProtection => ['required', 'boolean'],
            self::OrderPhoneVerification => ['required', 'boolean', new RequiresSmsProvider(masterCodeIsEnough: true)],
            self::OrderConfirmationSms => ['required', 'boolean', new RequiresSmsProvider],
            self::DuplicateOrderMinutes => ['required', 'integer', 'min:1', 'max:1440'],
            self::CourierMinSuccessRate => ['required', 'integer', 'min:1', 'max:100'],
            self::CourierMinParcels => ['required', 'integer', 'min:1', 'max:100'],
            self::LogoUrl,
            self::FaviconUrl,
            self::InvoiceLogoUrl => [],
        };
    }

    /**
     * Whether the storefront may read this setting without signing in.
     */
    public function isPublic(): bool
    {
        return match ($this) {
            self::StoreName,
            self::StoreEmail,
            self::StorePhone,
            self::StoreAddress,
            self::CashOnDeliveryEnabled,
            self::BankTransferEnabled,
            self::BankTransferInstructions,
            self::OrderPhoneVerification,
            self::LogoUrl,
            self::FaviconUrl => true,
            default => false,
        };
    }

    /**
     * Whether this setting holds the URL of an uploaded system file.
     *
     * Those are set by uploading the file, never by typing a URL, so they are
     * read only through the ordinary settings update.
     */
    public function isAsset(): bool
    {
        return in_array($this, [self::LogoUrl, self::FaviconUrl, self::InvoiceLogoUrl], true);
    }

    /**
     * The settings an administrator may edit by value.
     *
     * @return list<self>
     */
    public static function editable(): array
    {
        return array_values(array_filter(self::cases(), static fn (self $key): bool => ! $key->isAsset()));
    }
}
