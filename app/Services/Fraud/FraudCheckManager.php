<?php

namespace App\Services\Fraud;

use App\Exceptions\FraudCheckUnavailableException;
use Illuminate\Support\Manager;

/**
 * Hands out the fraud-check provider the shop has connected.
 *
 * None exists yet: the client has not chosen one. When they do, add a
 * `create{Name}Provider()` method here returning the new class, its settings
 * to config/fraud.php, and set `FRAUD_CHECK_DRIVER`. Nothing that calls
 * {@see provider()} changes.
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
        return $this->getDefaultDriver() !== null;
    }

    /**
     * @throws FraudCheckUnavailableException
     */
    public function provider(): FraudCheckProvider
    {
        $name = $this->getDefaultDriver();

        if ($name === null) {
            throw new FraudCheckUnavailableException;
        }

        $provider = $this->driver($name);

        if (! $provider instanceof FraudCheckProvider) {
            throw new FraudCheckUnavailableException;
        }

        return $provider;
    }

    /**
     * Laravel's own driver naming is `create{Name}Driver`; providers read
     * better as providers.
     */
    protected function createDriver($driver)
    {
        if (isset($this->customCreators[$driver])) {
            return $this->callCustomCreator($driver);
        }

        $method = 'create'.str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $driver))).'Provider';

        if (method_exists($this, $method)) {
            return $this->$method();
        }

        throw new FraudCheckUnavailableException("The fraud-check provider \"{$driver}\" is not installed.");
    }
}
