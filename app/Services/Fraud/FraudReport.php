<?php

namespace App\Services\Fraud;

use App\Enums\SettingKey;
use App\Services\Settings\SettingsRepository;

/**
 * Puts together what the Fraud check tab shows for one mobile number: the
 * shop's own delivery history, whether staff have blocked or trusted it,
 * what courier protection would decide at checkout, and - only when staff
 * ask - the fraud-check provider's figures.
 */
class FraudReport
{
    public function __construct(
        protected DeliveryHistory $history,
        protected ContactRules $rules,
        protected FraudCheckManager $providers,
        protected SettingsRepository $settings,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(string $phone, bool $askProvider = false): array
    {
        $history = $this->history->forPhone($phone);
        $rule = $this->rules->forPhone($phone);

        return [
            'phone' => $phone,
            'rule' => $rule === null ? null : [
                'id' => $rule->id,
                'rule' => $rule->rule,
                'reason' => $rule->reason,
            ],
            'shop' => $history,
            'checkout' => $this->checkoutVerdict($history),
            'provider' => $askProvider ? $this->askProvider($phone) : [
                'connected' => $this->providers->isConnected(),
                'checked' => false,
            ],
        ];
    }

    /**
     * What courier protection would decide right now, so staff can see why a
     * customer was turned away - or would be.
     *
     * @param  array{finished: int, success_rate: int|null}  $history
     * @return array{courier_protection: bool, min_success_rate: int, min_parcels: int, would_block: bool}
     */
    protected function checkoutVerdict(array $history): array
    {
        $on = $this->settings->boolean(SettingKey::CourierProtection);
        $minRate = $this->settings->integer(SettingKey::CourierMinSuccessRate);
        $minParcels = max(1, $this->settings->integer(SettingKey::CourierMinParcels));

        return [
            'courier_protection' => $on,
            'min_success_rate' => $minRate,
            'min_parcels' => $minParcels,
            'would_block' => $on
                && $history['finished'] >= $minParcels
                && ($history['success_rate'] ?? 100) < $minRate,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function askProvider(string $phone): array
    {
        $provider = $this->providers->provider();

        return ['connected' => true, 'checked' => true, 'name' => $provider->name(), 'checked_at' => now()->toAtomString()]
            + $provider->check($phone);
    }
}
