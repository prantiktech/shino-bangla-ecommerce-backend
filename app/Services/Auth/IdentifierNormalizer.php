<?php

namespace App\Services\Auth;

use App\Enums\ContactChannel;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Turns what a shopper typed into the login box into one canonical form.
 *
 * Bangladeshi mobile numbers are written many ways - 01712345678,
 * 8801712345678, +880 1712-345678 - and every one must land on the same
 * account, or a customer could register the same number twice and the unique
 * index would mean nothing. Numbers are stored as +8801XXXXXXXXX. Only valid
 * operator prefixes (013-019) are accepted.
 *
 * Bangla digits (০-৯) are accepted too, since that is what a Bangla keyboard
 * types.
 */
class IdentifierNormalizer
{
    protected const string MOBILE_PATTERN = '/^(?:\+?88)?(01[3-9]\d{8})$/';

    public function normalize(string $input): ?Identifier
    {
        $input = trim($input);

        if ($input === '') {
            return null;
        }

        if (str_contains($input, '@')) {
            $email = Str::lower($input);

            return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
                ? new Identifier(ContactChannel::Email, $email)
                : null;
        }

        $digits = preg_replace('/[\s\-().]/', '', strtr($input, [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
        ])) ?? '';

        return preg_match(self::MOBILE_PATTERN, $digits, $matches) === 1
            ? new Identifier(ContactChannel::Phone, '+88'.$matches[1])
            : null;
    }

    /**
     * The account an identifier belongs to, if any.
     */
    public function findUser(Identifier $identifier): ?User
    {
        return User::query()->where($identifier->column(), $identifier->value)->first();
    }
}
