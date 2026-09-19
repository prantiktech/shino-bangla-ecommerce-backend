<?php

namespace App\Enums;

/**
 * The streams the activity log is divided into, so the back office can show
 * one kind of history without wading through the others.
 */
enum ActivityLogName: string
{
    /** Changes staff make in the back office. */
    case Admin = 'admin';

    /** Things shoppers do to their own account and orders. */
    case Account = 'account';

    /** Failed sign-ins, OTP failures and refused access. */
    case Security = 'security';

    /** Changes the application makes on its own: payments, expiries. */
    case System = 'system';
}
