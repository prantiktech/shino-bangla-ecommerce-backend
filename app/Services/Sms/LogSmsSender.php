<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Writes text messages to the log instead of sending them. For development,
 * and for production until an SMS gateway is configured.
 *
 * The log will then contain one-time codes, so it must not be used in
 * production once real customers sign up by phone.
 */
class LogSmsSender implements SmsSender
{
    public function __construct(protected ?string $channel = null) {}

    public function send(string $to, string $message): void
    {
        Log::channel($this->channel)->info('SMS (not sent: log driver)', [
            'to' => $to,
            'message' => $message,
        ]);
    }
}
