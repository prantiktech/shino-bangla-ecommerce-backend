<?php

namespace App\Enums;

/**
 * The fraud-check services the shop can ask about a mobile number.
 */
enum FraudProviderName: string
{
    case FraudChecker = 'fraudchecker';

    public function label(): string
    {
        return match ($this) {
            self::FraudChecker => 'FraudChecker',
        };
    }

    /**
     * What the settings screen asks for: the service's address and the key it
     * issued. A secret is never shown again in full once saved; `default` is
     * what the form can fill in before the owner types anything.
     *
     * @return array<string, array{label: string, secret: bool, default: string|null}>
     */
    public function credentialFields(): array
    {
        return match ($this) {
            self::FraudChecker => [
                'api_url' => ['label' => 'API URL', 'secret' => false, 'default' => $this->defaultUrl()],
                'api_key' => ['label' => 'API key', 'secret' => true, 'default' => null],
            ],
        };
    }

    /**
     * Validation for one field, on top of being a short string.
     *
     * An address must be https: the key is sent to it, so it may not be
     * pointed at plain HTTP or at anything that is not a web address.
     *
     * @return list<string>
     */
    public function credentialRules(string $key): array
    {
        return $key === 'api_url' ? ['url:https'] : [];
    }

    protected function defaultUrl(): ?string
    {
        $url = config("fraud.drivers.{$this->value}.url");

        return is_string($url) && $url !== '' ? $url : null;
    }
}
