<?php

namespace App\Services\Sms;

/**
 * Something that delivers a text message to a mobile number.
 *
 * Only the `log` driver exists: it writes messages to the application log, so
 * every SMS flow can be exercised before a gateway is chosen. A Bangladeshi
 * SMS gateway is added by implementing this interface and registering it in
 * {@see SmsManager}.
 */
interface SmsSender
{
    /**
     * @param  string  $to  a normalised number, +8801XXXXXXXXX
     */
    public function send(string $to, string $message): void;
}
