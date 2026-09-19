<?php

namespace App\Rules;

use App\Services\Auth\IdentifierNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An email address or a Bangladeshi mobile number, in any common spelling.
 */
class ContactIdentifier implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || app(IdentifierNormalizer::class)->normalize($value) === null) {
            $fail('Enter a valid email address or Bangladeshi mobile number.');
        }
    }
}
