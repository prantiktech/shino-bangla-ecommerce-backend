<?php

namespace App\Events;

use App\Enums\ContactChannel;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An account has just proved it owns an email address or phone number - by
 * one-time code, or through Google for an email.
 *
 * This is the moment guest orders placed with that address or number can
 * safely be attached to the account: ownership has been proven, so nobody can
 * claim someone else's orders by typing their number.
 */
class ContactVerified
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly User $user,
        public readonly ContactChannel $channel,
    ) {}
}
