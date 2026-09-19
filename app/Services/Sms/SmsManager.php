<?php

namespace App\Services\Sms;

use Illuminate\Support\Manager;

/**
 * Builds SMS drivers by name, from `config/sms.php`.
 *
 * To connect a gateway, write a class implementing {@see SmsSender}, add a
 * `create<Name>Driver()` method here that builds it from its config, and set
 * `SMS_DRIVER` to its name.
 *
 * @method SmsSender driver(?string $driver = null)
 */
class SmsManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('sms.driver', 'log');
    }

    protected function createLogDriver(): SmsSender
    {
        $channel = $this->config->get('sms.drivers.log.channel');

        return new LogSmsSender(is_string($channel) ? $channel : null);
    }
}
