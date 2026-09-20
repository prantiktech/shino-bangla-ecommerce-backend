<?php

namespace App\Rules;

use App\Services\Auth\IdentifierNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An email address or a Bangladeshi mobile number, in any common spelling.
 *
 * `phoneOnly` narrows it to a mobile number, for the places that need one the
 * shop can actually ring: a delivery address, or a guest order.
 */
class ContactIdentifier implements ValidationRule
{
    public function __construct(protected bool $phoneOnly = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $identifier = is_string($value) ? app(IdentifierNormalizer::class)->normalize($value) : null;

        if ($identifier === null || ($this->phoneOnly && $identifier->isEmail())) {
            $fail($this->phoneOnly
                ? 'Enter a valid Bangladeshi mobile number.'
                : 'Enter a valid email address or Bangladeshi mobile number.');
        }
    }
}
