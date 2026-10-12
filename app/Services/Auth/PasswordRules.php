<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Validation\Rules\Password;

/**
 * Which password rule applies to whom.
 *
 * Customers choose any password of at least four characters (owner's
 * decision, 2026-10-12: a long, mixed password at sign-up was costing the
 * shop customers). Staff keep the full policy in {@see Password::defaults()} -
 * twelve characters, mixed case, numbers and symbols - because a staff
 * account can see every order and every customer.
 */
final class PasswordRules
{
    /**
     * @return list<string>
     */
    public static function customer(): array
    {
        // 255 is a sanity cap on what gets hashed, not a policy.
        return ['min:'.(int) config('security.password.customer_min_length'), 'max:255'];
    }

    /**
     * The rule for somebody already known: staff get the full policy.
     *
     * @return list<string|Password>
     */
    public static function for(?User $user): array
    {
        return $user !== null && $user->isStaff() ? [Password::defaults()] : self::customer();
    }
}
