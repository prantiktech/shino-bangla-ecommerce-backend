<?php

namespace App\Enums;

/**
 * What a one-time code was issued for.
 *
 * A code only ever works for the purpose it was sent for, so a code from a
 * password reset message cannot be replayed to verify a new account, or the
 * other way round.
 */
enum OtpPurpose: string
{
    /** Proving a newly registered email address or phone number. */
    case Verify = 'verify';

    /** Proving ownership of the account before setting a new password. */
    case PasswordReset = 'password_reset';

    /** Proving a new email address or phone number on a signed-in account. */
    case ContactChange = 'contact_change';

    /** Proving the mobile number on an order before it is placed. */
    case OrderVerification = 'order_verification';
}
