<?php

namespace App\Services\Fraud;

use App\Enums\FraudProviderName;
use App\Exceptions\FraudCheckUnavailableException;
use App\Models\FraudCheckAccount;
use Illuminate\Support\Manager;

/**
 * Hands out the fraud-check provider staff are asking.
 *
 * Normally that is the one the owner switched on under Fraud check settings,
 * with the key entered there. `FRAUD_CHECK_DRIVER` overrides it, for a
 * provider registered with {@see extend()} - which is how tests stand one in.
 *
 * Adding a service: a case on {@see FraudProviderName}, a class implementing
 * {@see FraudCheckProvider}, and a line in {@see forAccount()}.
 */
class FraudCheckManager extends Manager
{
    public function getDefaultDriver(): ?string
    {
        $driver = $this->config->get('fraud.driver');

        return is_string($driver) && $driver !== '' ? $driver : null;
    }

    public function isConnected(): bool
    {
        return $this->getDefaultDriver() !== null || FraudCheckAccount::active() !== null;
    }

    /**
     * @throws FraudCheckUnavailableException
     */
    public function provider(): FraudCheckProvider
    {
        $name = $this->getDefaultDriver();

        if ($name === null) {
            $account = FraudCheckAccount::active();

            if ($account === null) {
                throw new FraudCheckUnavailableException;
            }

            // Built fresh each time, so a key changed a moment ago is used.
            return $this->forAccount($account);
        }

        $provider = $this->driver($name);

        if (! $provider instanceof FraudCheckProvider) {
            throw new FraudCheckUnavailableException;
        }

        return $provider;
    }

    public function forAccount(FraudCheckAccount $account): FraudCheckProvider
    {
        return match ($account->provider) {
            FraudProviderName::FraudChecker => new FraudCheckerProvider($account),
        };
    }

    /**
     * Only providers registered with {@see extend()} are made by name.
     */
    protected function createDriver($driver)
    {
        if (isset($this->customCreators[$driver])) {
            return $this->callCustomCreator($driver);
        }

        throw new FraudCheckUnavailableException("The fraud-check provider \"{$driver}\" is not installed.");
    }
}
