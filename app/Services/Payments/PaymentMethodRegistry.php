<?php

namespace App\Services\Payments;

use App\Enums\PaymentMethod;
use App\Enums\SettingKey;
use App\Exceptions\PaymentMethodUnavailableException;
use App\Services\Settings\SettingsRepository;

/**
 * Which ways of paying the shop is currently offering.
 *
 * One place decides, so the checkout page, the Buy Now panel and the order
 * being placed cannot disagree: a method the shopper was shown is a method
 * the API will accept, and one switched off mid-checkout is refused rather
 * than taken.
 */
class PaymentMethodRegistry
{
    public function __construct(protected SettingsRepository $settings) {}

    /**
     * @return list<PaymentMethod>
     */
    public function available(): array
    {
        return array_values(array_filter(
            PaymentMethod::cases(),
            fn (PaymentMethod $method): bool => $this->isAvailable($method),
        ));
    }

    public function isAvailable(PaymentMethod $method): bool
    {
        $setting = $method->settingKey();

        if ($setting !== null) {
            return $this->settings->boolean($setting);
        }

        // Gateways need credentials as well as a switch: offering one the
        // server cannot talk to would strand the shopper on a broken page.
        return $method !== PaymentMethod::SslCommerz || is_string(config('services.sslcommerz.store_id'));
    }

    /**
     * How each available method is described to the shopper, with whatever it
     * needs them to know - the bank details, for a transfer.
     *
     * @return list<array<string, mixed>>
     */
    public function forCheckout(): array
    {
        return array_map(fn (PaymentMethod $method): array => [
            'method' => $method,
            'label' => $method->label(),
            'is_online' => $method->isOnline(),
            'instructions' => $method === PaymentMethod::BankTransfer
                ? $this->settings->string(SettingKey::BankTransferInstructions)
                : null,
        ], $this->available());
    }

    /**
     * @throws PaymentMethodUnavailableException
     */
    public function assertAvailable(PaymentMethod $method): void
    {
        if (! $this->isAvailable($method)) {
            throw new PaymentMethodUnavailableException;
        }
    }
}
