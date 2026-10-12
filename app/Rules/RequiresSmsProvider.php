<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses to switch on a setting that sends SMS while there is nothing to send
 * them with: on the `log` driver every message only goes to the log file, so
 * turning order verification on would stop every order.
 *
 * Mobile verification may also be switched on while the stand-in master code
 * works (outside production, `OTP_MASTER_CODE` set), so it can be tried on a
 * staging server before the gateway arrives.
 */
class RequiresSmsProvider implements ValidationRule
{
    public function __construct(protected bool $masterCodeIsEnough = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! filter_var($value, FILTER_VALIDATE_BOOL) || self::smsAvailable($this->masterCodeIsEnough)) {
            return;
        }

        $fail('Connect an SMS provider before switching this on: until then no SMS can be sent.');
    }

    public static function smsAvailable(bool $masterCodeIsEnough = false): bool
    {
        if (config('sms.driver') !== 'log') {
            return true;
        }

        return $masterCodeIsEnough
            && (string) config('security.otp.master_code') !== ''
            && ! app()->isProduction();
    }
}
